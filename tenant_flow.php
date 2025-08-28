#!/usr/bin/env php
<?php
/**
 * tenant_flow.php
 * Automatiza pasos 2.1 - 2.7 del flujo de creación de tenant.
 *
 * Uso (ejemplo Dev):
 *  php tenant_flow.php \
 *    --repo="https://github.com/bccarrillo/test-newtenant.git" \
 *    --branch="Dev" \
 *    --tenant="ACME" \
 *    --email="ops@acme.com" \
 *    --workdir="/tmp/test-newtenant-ACME-Dev" \
 *    --newgitbranch="pruebas/add-tenant-ACME" \
 *    --connector-key="new_gateway" \
 *    --connector-name="New Gateway"
 *
 * Variables de entorno (opcional) para auth HTTPS:
 *   GITHUB_TOKEN  (PAT recomendado)  -> el script lo inserta temporalmente en la URL si aplica.
 */

ini_set('display_errors','1'); error_reporting(E_ALL);

function fail($m,$c=1){fwrite(STDERR,"[ERROR] $m\n");exit($c);}
function info($m){fwrite(STDOUT,"[INFO] $m\n");}

function run($cmd,$cwd=null){
  $desc=[1=>['pipe','w'],2=>['pipe','w']];
  $p=proc_open($cmd,$desc,$pipes,$cwd?:null);
  if(!is_resource($p)) fail("No se pudo ejecutar: $cmd");
  $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
  $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
  $st=proc_close($p);
  if($st!==0) fail("Comando falló ($st): $cmd\n$err");
  return $out;
}
function pth(...$parts){ return preg_replace('#[\\/]+#', DIRECTORY_SEPARATOR, join(DIRECTORY_SEPARATOR,$parts)); }
function rcopy($src,$dst){
  if(!is_dir($src)) fail("No existe origen: $src");
  if(!is_dir($dst) && !mkdir($dst,0777,true) && !is_dir($dst)) fail("No se pudo crear: $dst");
  $d=opendir($src); if($d===false) fail("No se pudo abrir: $src");
  while(false!==($f=readdir($d))){
    if($f==='.'||$f==='..') continue;
    $s=pth($src,$f); $t=pth($dst,$f);
    if(is_dir($s)) rcopy($s,$t); else { if(!copy($s,$t)) fail("No se pudo copiar $s -> $t"); }
  }
  closedir($d);
}
function readText($f){ $t=@file_get_contents($f); if($t===false) fail("No se pudo leer: $f"); return $t; }
function writeText($f,$txt){
  if(!is_dir(dirname($f)) && !mkdir(dirname($f),0777,true) && !is_dir(dirname($f))) fail("No dir: ".dirname($f));
  if(file_put_contents($f,$txt)===false) fail("No se pudo escribir: $f");
}
function setPropertiesKV($file,$pairs){
  $lines=file_exists($file)?file($file,FILE_IGNORE_NEW_LINES):[];
  if($lines===false) fail("No se pudo leer: $file");
  $idx=[];
  foreach($lines as $i=>$ln){
    if(preg_match('/^\s*#/',$ln) || trim($ln)==='') continue;
    if(strpos($ln,'=')!==false){ [$k,$v]=explode('=',$ln,2); $idx[trim($k)]=$i; }
  }
  foreach($pairs as $k=>$v){
    if(isset($idx[$k])) $lines[$idx[$k]]="$k=$v";
    else $lines[]="$k=$v";
  }
  $out=implode(PHP_EOL,$lines); if(substr($out,-1)!=="\n") $out.="\n";
  writeText($file,$out);
}
function findEnvProperties($tenantDir,$branch){
  $f=pth($tenantDir,$branch.'.properties'); if(file_exists($f)) return $f;
  // fallback case-insensitive
  $rgx='/^'.preg_quote($branch,'/').'.*\.properties$/i';
  foreach(scandir($tenantDir) as $fn){ if(preg_match($rgx,$fn)) return pth($tenantDir,$fn); }
  fail("No se encontró {branch}.properties en $tenantDir");
}

/** Extrae bloque "# COMMON DEFINITIONS" (incluye el encabezado) */
function extractCommonBlock($txt){
  $p='/(^|\R)\s*#\s*COMMON DEFINITIONS[^\r\n]*\R/i';
  if(!preg_match($p,$txt,$m,PREG_OFFSET_CAPTURE)) return [null,null,null];
  $start = $m[0][1];
  $after = substr($txt,$start+strlen($m[0][0]));
  if(preg_match('/\R\s*#\s*[A-Z0-9 _-]+(?:SECTION)?\s*\R/',$after,$m2,PREG_OFFSET_CAPTURE)){
    $end = $start+strlen($m[0][0])+$m2[0][1];
  } else $end=strlen($txt);
  return [substr($txt,$start,$end-$start), $start, $end];
}

/** Reemplaza o inserta el bloque COMMON en un archivo */
function replaceCommonBlockInFile($file,$block){
  $txt=readText($file);
  [$blk,$s,$e]=extractCommonBlock($txt);
  if($blk===null){
    $sep = (str_ends_with($txt,"\n")?"":PHP_EOL);
    $new = $txt.$sep.$block;
  }else{
    $new = substr($txt,0,$s).$block.substr($txt,$e);
  }
  if($new!==$txt) writeText($file,$new);
}

/** Incrementa common.connector.count y agrega el bloque del conector N */
function addConnectorInCommon(&$txt,$key,$display){
  // asegúrate de tener COMMON; si no, crea uno simple al final
  [$block,$s,$e] = extractCommonBlock($txt);
  if($block===null){
    $block = "# COMMON DEFINITIONS".PHP_EOL."common.connector.count=0".PHP_EOL;
    $txt .= (str_ends_with($txt,"\n")?"":PHP_EOL).$block.PHP_EOL;
    [$block,$s,$e] = extractCommonBlock($txt);
  }
  // Si ya existe el key, no hacer nada
  if(stripos($block,"$key")!==false) return false;

  // Lee count
  $count = 0;
  if(preg_match('/^\s*common\.connector\.count\s*=\s*(\d+)/mi',$block,$m)) $count=(int)$m[1];
  $next = $count+1;

  // reemplaza count
  $block = preg_replace('/(^\s*common\.connector\.count\s*=\s*)(\d+)/mi', '${1}'.$next, $block, 1, $done);
  if(!$done){ // no había count, lo agregamos al inicio del bloque
    $block = preg_replace('/^(\s*#\s*COMMON DEFINITIONS[^\r\n]*\R)/i', '${1}common.connector.count='.$next.PHP_EOL, $block, 1);
  }

  // agrega el conector
  $add  = "common.connector.$next.key=$key".PHP_EOL;
  $add .= "common.connector.$next.enabled=true".PHP_EOL;
  // Si tu formato requiere nombre/label, descomenta:
  // $add .= "common.connector.$next.display=". $display . PHP_EOL;

  // Inserta al final del bloque
  if(!str_ends_with($block,"\n")) $block.="\n";
  $block .= $add;

  // Sustituye en el txt
  $txt = substr($txt,0,$s).$block.substr($txt,$e);
  return true;
}

/** Intenta parchear sql/4_custom_connector.tsql añadiendo ('key','Display') al VALUES */
function patchTsql($file,$key,$display){
  if(!file_exists($file)){ info("No existe $file, se creará con plantilla mínima."); 
    $tpl = "-- Auto-created by tenant_flow.php\nINSERT INTO dbo.Connectors (connector_key, display_name)\nSELECT v.key, v.display\nFROM (VALUES\n   ('".$key."', '".addslashes($display)."')\n) AS v(key, display)\nWHERE NOT EXISTS (SELECT 1 FROM dbo.Connectors c WHERE c.connector_key = v.key);\n";
    writeText($file,$tpl); return true;
  }
  $txt = readText($file);
  if(stripos($txt,"'".$key."'")!==false){ info("El conector ya aparece en $file, no se duplica."); return false; }

  // Intenta insertar antes de ") AS v("
  $new = preg_replace(
    '/\)\s*AS\s+v\s*\(/i',
    ",\n   ('".str_replace("'","''",$key)."', '".str_replace("'","''",$display)."')\n) AS v(",
    $txt,
    1,
    $count
  );
  if($count===1){ writeText($file,$new); return true; }

  // Fallback: anexar instrucciones al final
  $append = "\n-- AUTO-ADD (manual): agrega este conector en el VALUES del INSERT\n-- ('".$key."', '".addslashes($display)."')\n";
  writeText($file, $txt.$append);
  info("No se pudo localizar bloque (VALUES ... ) en $file; se agregó nota al final.");
  return true;
}

// --------- CLI opts ----------
$opt = getopt('',[
  'repo:','branch:','tenant:','email:','workdir:','newgitbranch::',
  'connector-key::','connector-name::','no-push::'
]);

foreach(['repo','branch','tenant','email','workdir'] as $r){
  if(empty($opt[$r])) fail("Falta --$r");
}

$repo   = $opt['repo'];
$branch = $opt['branch'];               // Dev | Stage | Prod
$tenant = $opt['tenant'];               // ACME
$email  = $opt['email'];                // ops@acme.com
$work   = rtrim($opt['workdir']);
$newBr  = $opt['newgitbranch'] ?? sprintf('pruebas/add-tenant-%s-%s', preg_replace('/\s+/','-',$tenant), $branch);
$ckey   = $opt['connector-key'] ?? null;
$cname  = $opt['connector-name'] ?? ($ckey ? $ckey : null);
$doPush = !isset($opt['no-push']);

if(!is_dir($work) && !mkdir($work,0777,true) && !is_dir($work)) fail("No se pudo crear workdir: $work");
if(is_dir($work) && count(scandir($work))>2) fail("El workdir debe estar vacío: $work");

$gitVer=trim(shell_exec('git --version')??''); if($gitVer==='') fail("No se detectó git en PATH.");

// Soporte PAT por entorno
$tok = getenv('GITHUB_TOKEN') ?: getenv('GIT_PAT');
if($tok && preg_match('#^https://github\.com/#i',$repo)){
  $repo = preg_replace('#^https://github\.com/#i','https://'.$tok.'@github.com/',$repo,1);
  info("Usando token de entorno para autenticación GitHub (HTTPS).");
}

// 2.1 clone
info("Clonando repo...");
run(sprintf('git clone %s "%s"', escapeshellarg($repo), $work));

// 2.2 checkout a la rama base y crear rama de pruebas
info("Cambiando a rama base: $branch");
$cmd = sprintf('git -C "%s" checkout %s', $work, escapeshellarg($branch));
$ok = true;
try{ run($cmd); } catch(Throwable $e){
  info("La rama $branch no existe en local. Intentando crearla desde remoto o main...");
  try { run(sprintf('git -C "%s" fetch origin', $work)); run($cmd); }
  catch(Throwable $e2){
    run(sprintf('git -C "%s" checkout -b %s', $work, escapeshellarg($branch)));
  }
}
info("Creando rama de pruebas: $newBr");
run(sprintf('git -C "%s" checkout -b %s', $work, escapeshellarg($newBr)));

// 2.3–2.4 duplicar FUNDZ → tenant
$tenantsPath=pth($work,'tenant-config','tenants');
$src=pth($tenantsPath,'FUNDZ'); if(!is_dir($src)) fail("No existe plantilla FUNDZ en $tenantsPath");
$dst=pth($tenantsPath,$tenant);
if(is_dir($dst)) fail("El tenant destino ya existe: $dst");
info("Duplicando FUNDZ → $tenant");
rcopy($src,$dst);

// 2.5 editar {branch}.properties
$prop = findEnvProperties($dst,$branch);
info("Editando $prop");
setPropertiesKV($prop,[
  'tenant.name'=>$tenant,
  'admin.email'=>$email,
]);

// 2.6.2 habilitar conector (opcional)
$commonChanged = false;
if($ckey){
  info("Habilitando conector en COMMON DEFINITIONS: $ckey");
  $txt = readText($prop);
  $commonChanged = addConnectorInCommon($txt,$ckey,$cname ?? $ckey);
  if($commonChanged){ writeText($prop,$txt); }

  $tsql = pth($work,'sql','4_custom_connector.tsql');
  info("Actualizando $tsql");
  patchTsql($tsql,$ckey,$cname ?? $ckey);
}

// 2.6.1 sincronizar COMMON a todos los tenants del mismo ambiente
info("Sincronizando COMMON DEFINITIONS en todos los tenants ($branch)...");
$srcTxt = readText($prop);
[$block] = extractCommonBlock($srcTxt);
if($block!==null){
  foreach(array_filter(scandir($tenantsPath), fn($d)=>$d!=='.'&&$d!=='..' && is_dir(pth($tenantsPath,$d))) as $t){
    $file = pth($tenantsPath,$t,$branch.'.properties');
    // fallback de nombre
    if(!file_exists($file)){
      $rgx='/^'.preg_quote($branch,'/').'.*\.properties$/i';
      $match=null; foreach(scandir(pth($tenantsPath,$t)) as $f){ if(preg_match($rgx,$f)){ $match=pth($tenantsPath,$t,$f); break; } }
      if(!$match) continue; $file=$match;
    }
    replaceCommonBlockInFile($file,$block);
  }
} else {
  info("No se encontró bloque COMMON en $prop; sincronización omitida.");
}

// 2.7 commit/push
info("Commit y push...");
run(sprintf('git -C "%s" add .', $work));
$cm = 'Tenant '.$tenant.' on '.$branch.': set tenant.name/admin.email'
     .($ckey?(' + enable connector '.$ckey):'')
     .' + sync COMMON';
run(sprintf('git -C "%s" commit -m %s', $work, escapeshellarg($cm)));

if($doPush){
  run(sprintf('git -C "%s" push --set-upstream origin %s', $work, escapeshellarg($newBr)));
  info("Listo. Cambios empujados a rama remota: $newBr");
}else{
  info("Push omitido (--no-push). Revisa local y sube cuando quieras.");
}

info("Proceso completado.");

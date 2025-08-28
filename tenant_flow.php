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
 * Autenticación HTTPS:
 *  - Variable de entorno: GITHUB_TOKEN (o GIT_PAT)
 *  - Parámetro opcional: --token="XXXX"
 * El token se inyecta SOLO en los comandos de clone/push y NO se guarda en .git/config
 */

ini_set('display_errors','1'); error_reporting(E_ALL);

function fail($m,$c=1){fwrite(STDERR,"[ERROR] $m\n");exit($c);}
function info($m){fwrite(STDOUT,"[INFO] $m\n");}

/** Ejecuta un comando y falla si el exit code != 0 */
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

/** Helpers */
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

/** .properties: set KV preservando el resto */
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

/** Encuentra {branch}.properties (case-insensitive fallback) */
function findEnvProperties($tenantDir,$branch){
  $f=pth($tenantDir,$branch.'.properties'); if(file_exists($f)) return $f;
  $rgx='/^'.preg_quote($branch,'/').'.*\.properties$/i';
  foreach(scandir($tenantDir) as $fn){ if(preg_match($rgx,$fn)) return pth($tenantDir,$fn); }
  fail("No se encontró {branch}.properties en $tenantDir");
}

/** COMMON DEFINITIONS: extraer/insertar/reemplazar */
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

/** COMMON: +connector */
function addConnectorInCommon(&$txt,$key,$display){
  [$block,$s,$e] = extractCommonBlock($txt);
  if($block===null){
    $block = "# COMMON DEFINITIONS".PHP_EOL."common.connector.count=0".PHP_EOL;
    $txt .= (str_ends_with($txt,"\n")?"":PHP_EOL).$block.PHP_EOL;
    [$block,$s,$e] = extractCommonBlock($txt);
  }
  if(stripos($block,"$key")!==false) return false;
  $count = 0;
  if(preg_match('/^\s*common\.connector\.count\s*=\s*(\d+)/mi',$block,$m)) $count=(int)$m[1];
  $next = $count+1;
  $block = preg_replace('/(^\s*common\.connector\.count\s*=\s*)(\d+)/mi', '${1}'.$next, $block, 1, $done);
  if(!$done){
    $block = preg_replace('/^(\s*#\s*COMMON DEFINITIONS[^\r\n]*\R)/i', '${1}common.connector.count='.$next.PHP_EOL, $block, 1);
  }
  $add  = "common.connector.$next.key=$key".PHP_EOL;
  $add .= "common.connector.$next.enabled=true".PHP_EOL;
  if(!str_ends_with($block,"\n")) $block.="\n";
  $block .= $add;
  $txt = substr($txt,0,$s).$block.substr($txt,$e);
  return true;
}

/** Parchea sql/4_custom_connector.tsql */
function patchTsql($file,$key,$display){
  if(!file_exists($file)){
    info("No existe $file, se creará con plantilla mínima.");
    $tpl = "-- Auto-created by tenant_flow.php\nINSERT INTO dbo.Connectors (connector_key, display_name)\nSELECT v.key, v.display\nFROM (VALUES\n   ('".$key."', '".addslashes($display)."')\n) AS v(key, display)\nWHERE NOT EXISTS (SELECT 1 FROM dbo.Connectors c WHERE c.connector_key = v.key);\n";
    writeText($file,$tpl); return true;
  }
  $txt = readText($file);
  if(stripos($txt,"'".$key."'")!==false){ info("El conector ya aparece en $file, no se duplica."); return false; }
  $new = preg_replace('/\)\s*AS\s+v\s*\(/i', ",\n   ('".str_replace("'","''",$key)."', '".str_replace("'","''",$display)."')\n) AS v(", $txt, 1, $count);
  if($count===1){ writeText($file,$new); return true; }
  $append = "\n-- AUTO-ADD (manual): agrega este conector en el VALUES del INSERT\n-- ('".$key."', '".addslashes($display)."')\n";
  writeText($file, $txt.$append);
  info("No se pudo localizar bloque (VALUES ... ) en $file; se agregó nota al final.");
  return true;
}

/** --- Token helpers --- */
function cleanHttpsUrl(string $url): string {
  return preg_replace('#^https://[^@]+@#i', 'https://', $url);
}
function withToken(string $url, string $token): string {
  if (!preg_match('#^https://#i', $url)) return $url;
  $clean = cleanHttpsUrl($url);
  return preg_replace('#^https://#i', 'https://'.$token.'@', $clean, 1);
}

/** --------- CLI opts --------- */
$opt = getopt('',[
  'repo:','branch:','tenant:','email:','workdir:','newgitbranch::',
  'connector-key::','connector-name::','no-push::','token::'
]);

foreach(['repo','branch','tenant','email','workdir'] as $r){
  if(empty($opt[$r])) fail("Falta --$r");
}

$repo   = $opt['repo'];
$branch = $opt['branch'];               // Dev | Stage | Prod | main
$tenant = $opt['tenant'];               // ACME
$email  = $opt['email'];                // ops@acme.com
$work   = rtrim($opt['workdir']);
$newBr  = $opt['newgitbranch'] ?? sprintf('pruebas/add-tenant-%s-%s', preg_replace('/\s+/','-',$tenant), $branch);
$ckey   = $opt['connector-key'] ?? null;
$cname  = $opt['connector-name'] ?? ($ckey ? $ckey : null);
$doPush = !isset($opt['no-push']);
$token  = $opt['token'] ?? (getenv('GITHUB_TOKEN') ?: getenv('GIT_PAT') ?: null);

if(!is_dir($work) && !mkdir($work,0777,true) && !is_dir($work)) fail("No se pudo crear workdir: $work");
if(is_dir($work) && count(scandir($work))>2) fail("El workdir debe estar vacío: $work");

$gitVer=trim(shell_exec('git --version')??''); if($gitVer==='') fail("No se detectó git en PATH.");

/** 2.1 clone (usa token temporal si aplica) */
info("Clonando repo...");
$cloneUrl = ($token && preg_match('#^https://github\.com/#i',$repo)) ? withToken($repo, $token) : $repo;
run(sprintf('git clone %s "%s"', escapeshellarg($cloneUrl), $work));

// Limpia origin para que NO quede el token persistente
$cleanRepoUrl = cleanHttpsUrl($repo);
if ($cloneUrl !== $repo || $cleanRepoUrl !== $repo) {
  run(sprintf('git -C "%s" remote set-url origin %s', $work, escapeshellarg($cleanRepoUrl)));
}

/** 2.2 checkout a la rama base y crear rama de pruebas */
info("Cambiando a rama base: $branch");
$cmd = sprintf('git -C "%s" checkout %s', $work, escapeshellarg($branch));
try{ run($cmd); }
catch(Throwable $e){
  info("La rama $branch no existe en local. Intentando traerla de remoto...");
  try {
    run(sprintf('git -C "%s" fetch origin %s:%s', $work, escapeshellarg($branch), escapeshellarg($branch)));
    run($cmd);
  } catch(Throwable $e2){
    info("Creando rama $branch desde HEAD actual...");
    run(sprintf('git -C "%s" checkout -b %s', $work, escapeshellarg($branch)));
  }
}
info("Creando rama de pruebas: $newBr");
run(sprintf('git -C "%s" checkout -b %s', $work, escapeshellarg($newBr)));

/** 2.3–2.4 duplicar FUNDZ → tenant */
$tenantsPath=pth($work,'tenant-config','tenants');
$src=pth($tenantsPath,'FUNDZ'); if(!is_dir($src)) fail("No existe plantilla FUNDZ en $tenantsPath");
$dst=pth($tenantsPath,$tenant);
if(is_dir($dst)) fail("El tenant destino ya existe: $dst");
info("Duplicando FUNDZ → $tenant");
rcopy($src,$dst);

/** 2.5 editar {branch}.properties */
$prop = findEnvProperties($dst,$branch);
info("Editando $prop");
setPropertiesKV($prop,[
  'tenant.name'=>$tenant,
  'admin.email'=>$email,
]);

/** 2.6.2 habilitar conector (opcional) */
if($ckey){
  info("Habilitando conector en COMMON DEFINITIONS: $ckey");
  $txt = readText($prop);
  $changed = addConnectorInCommon($txt,$ckey,$cname ?? $ckey);
  if($changed){ writeText($prop,$txt); }
  $tsql = pth($work,'sql','4_custom_connector.tsql');
  info("Actualizando $tsql");
  patchTsql($tsql,$ckey,$cname ?? $ckey);
}

/** 2.6.1 sincronizar COMMON a todos los tenants del mismo ambiente */
info("Sincronizando COMMON DEFINITIONS en todos los tenants ($branch)...");
$srcTxt = readText($prop);
[$block] = extractCommonBlock($srcTxt);
if($block!==null){
  foreach(array_filter(scandir($tenantsPath), fn($d)=>$d!=='.'&&$d!=='..' && is_dir(pth($tenantsPath,$d))) as $t){
    $file = pth($tenantsPath,$t,$branch.'.properties');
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

/** 2.7 commit/push */
info("Commit y push...");
run(sprintf('git -C "%s" add .', $work));
$cm = 'Tenant '.$tenant.' on '.$branch.': set tenant.name/admin.email'
     .($ckey?(' + enable connector '.$ckey):'')
     .' + sync COMMON';
run(sprintf('git -C "%s" commit -m %s', $work, escapeshellarg($cm)));

if($doPush){
  if ($token && preg_match('#^https://github\.com/#i',$repo)) {
    // Push usando URL con token (no persiste en origin)
    $pushUrl = withToken($repo, $token);
    run(sprintf('git -C "%s" push %s HEAD:refs/heads/%s', $work, escapeshellarg($pushUrl), escapeshellarg($newBr)));
    // Configura upstream contra origin (limpio)
    run(sprintf('git -C "%s" branch --set-upstream-to=origin/%s %s', $work, escapeshellarg($newBr), escapeshellarg($newBr)));
    info("Listo. Cambios empujados usando token (remoto limpio).");
  } else {
    run(sprintf('git -C "%s" push --set-upstream origin %s', $work, escapeshellarg($newBr)));
    info("Listo. Cambios empujados a origin.");
  }
} else {
  info("Push omitido (--no-push). Revisa local y sube cuando quieras.");
}

info("Proceso completado.");

# Multi-tenant repo skeleton

## Estructura
```
tenant-config/
└─ tenants/
   └─ FUNDZ/
      ├─ Dev.properties
      ├─ Stage.properties
      └─ Prod.properties
sql/
└─ 4_custom_connector.tsql (plantilla)
```

### Flujo inicial
1. Clona tu repo vacío de GitHub (privado o público):
   ```bash
   git clone https://github.com/<owner>/<repo>.git
   cd <repo>
   ```
2. Copia el contenido de este ZIP dentro del repo clonado.
3. Crea y empuja la rama base que uses (Dev/Stage/Prod) o trabaja en `main` y luego crea ramas:
   ```bash
   git checkout -b Dev
   git add .
   git commit -m "Base multi-tenant: plantilla FUNDZ"
   git push -u origin Dev
   ```
4. Para crear un tenant nuevo (p. ej., ACME) en Dev:
   - Duplica `tenant-config/tenants/FUNDZ` a `ACME`
   - Edita `tenant-config/tenants/ACME/Dev.properties` y cambia:
     ```
     tenant.name=ACME
     admin.email=ops@acme.com
     ```
   - **ADVERTENCIA**: Mantén el bloque **COMMON DEFINITIONS** idéntico en **TODOS** los tenants del mismo ambiente (todos los `Dev.properties`, etc.).
5. Si habilitas un conector nuevo:
   - Aumenta `common.connector.count` y añade el bloque del nuevo conector en **COMMON DEFINITIONS**.
   - Actualiza el archivo `sql/4_custom_connector.tsql` con la entrada del conector y ejecútalo en tu base correspondiente.

### Scripts opcionales que puedes añadir
- `tools/add_tenant.php` → automatiza: duplicar FUNDZ, editar propiedades, commit/push.
- `tools/sync_common_defs.php` → sincroniza el bloque **COMMON DEFINITIONS** a todos los tenants de un ambiente.

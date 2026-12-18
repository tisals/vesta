$ErrorActionPreference = 'SilentlyContinue'
$envFile = 'D:\sitios desarrollo\Mercury\fastapi-backend\.env'
$db = @{}
Get-Content $envFile | Where-Object { $_ -match '^[A-Z_]+=' } | ForEach-Object {
  $p = $_.Split('=', 2); $db[$p[0]] = $p[1]
}
$u = $db['DB_USER']; $p = $db['DB_PASSWORD']; $n = $db['DB_NAME']
$container = 'mercurio-mariadb-dev'
Write-Output ("app user: {0}  db: {1}" -f $u, $n)

Write-Output "`n=== tablas de storage/credenciales en mercurio_dev ==="
docker exec $container mysql "-u$u" "-p$p" -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$n' AND (table_name LIKE '%storage%' OR table_name LIKE '%token%' OR table_name LIKE '%service_config%');" 2>&1 | Select-Object -First 20

Write-Output "`n=== columnas storage_configs ==="
docker exec $container mysql "-u$u" "-p$p" -N -e "SELECT column_name FROM information_schema.columns WHERE table_schema='$n' AND table_name='storage_configs';" 2>&1 | Select-Object -First 25

Write-Output "`n=== filas storage_configs ==="
docker exec $container mysql "-u$u" "-p$p" -e "SELECT * FROM $n.storage_configs\G" 2>&1 | Select-Object -First 40

Write-Output "`n=== tablas en brp_dev (el proyecto BRP) ==="
docker exec $container mysql "-u$u" "-p$p" -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='brp_dev';" 2>&1 | Select-Object -First 30
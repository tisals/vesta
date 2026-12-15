$ErrorActionPreference = 'SilentlyContinue'
$envFile = 'D:\sitios desarrollo\Mercury\fastapi-backend\.env'
$db = @{}
Get-Content $envFile | Where-Object { $_ -match '^[A-Z_]+=' } | ForEach-Object {
  $p = $_.Split('=', 2); $db[$p[0]] = $p[1]
}
$u = $db['DB_USER']; $p = $db['DB_PASSWORD']; $n = $db['DB_NAME']
$c = 'mercurio-mariadb-dev'

Write-Output "=== columnas storage_credentials ==="
docker exec $c mysql "-u$u" "-p$p" -N -e "SELECT column_name FROM information_schema.columns WHERE table_schema='$n' AND table_name='storage_credentials';" 2>&1 | Select-Object -First 20

Write-Output "`n=== credenciales (solo tipo/longitud/estado, sin el secreto) ==="
docker exec $c mysql "-u$u" "-p$p" -e "SELECT config_id, credential_type, IFNULL(LENGTH(encrypted_value),0) AS len, status, created_at FROM $n.storage_credentials;" 2>&1 | Select-Object -First 20

Write-Output "`n=== service_configs: google_sheets ==="
docker exec $c mysql "-u$u" "-p$p" -e "SELECT * FROM $n.service_configs WHERE service_id LIKE '%sheet%'\G" 2>&1 | Select-Object -First 30
$ErrorActionPreference = 'SilentlyContinue'
$envFile = 'D:\sitios desarrollo\Mercury\fastapi-backend\.env'
$db = @{}
Get-Content $envFile | Where-Object { $_ -match '^[A-Z_]+=' } | ForEach-Object {
  $p = $_.Split('=', 2); $db[$p[0]] = $p[1]
}
$u = $db['DB_USER']; $p = $db['DB_PASSWORD']; $n = $db['DB_NAME']
$c = 'mercurio-mariadb-dev'

Write-Output "=== storage_credentials (sin el secreto) ==="
docker exec $c mysql "-u$u" "-p$p" -e "SELECT id, storage_config_id, credential_type, credential_fingerprint, expires_at, created_at FROM $n.storage_credentials;" 2>&1 | Select-Object -First 20

Write-Output "`n=== test del adapter google_drive (admin) ==="
try {
  $r = Invoke-WebRequest -Uri 'http://localhost:8000/admin/api/storage-configs/55/test' -Method Post -Headers @{ 'X-Admin-API-Key'='dev-admin-key' } -TimeoutSec 40 -UseBasicParsing
  Write-Output ("HTTP {0}" -f $r.StatusCode)
  Write-Output $r.Content.Substring(0,[Math]::Min(900,$r.Content.Length))
} catch {
  Write-Output "ERROR: $($_.Exception.Message)"
  if ($_.ErrorDetails) { Write-Output $_.ErrorDetails.Message }
}

Write-Output "`n=== health del cloud_storage ==="
try {
  $r = Invoke-WebRequest -Uri 'http://localhost:8000/admin/api/cloud-storage/health' -Headers @{ 'X-Admin-API-Key'='dev-admin-key' } -TimeoutSec 25 -UseBasicParsing
  Write-Output $r.Content.Substring(0,[Math]::Min(900,$r.Content.Length))
} catch {
  Write-Output "ERROR: $($_.Exception.Message)"
  if ($_.ErrorDetails) { Write-Output $_.ErrorDetails.Message }
}
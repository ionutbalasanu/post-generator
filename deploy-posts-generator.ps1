# deploy-posts-generator.ps1
$ErrorActionPreference = "Stop"

# === CONFIG ===
$ServerIp   = "46.225.121.248"
$ServerUser = "ionut"
$KeyPath    = "$env:USERPROFILE\.ssh\hetzner_ed25519"
$Domain     = "postgen.novaweb.ro"   # doar informativ, nu e folosit la deploy
$RemoteArchive = "/home/ionut/posts-generator.tar.gz"

# === PATHS ===
$PluginDir = (Get-Location).Path
# plugin dir = ...\local-wp\wp-content\plugins\posts-generator
# project root = ...\local-wp
$PluginDir = (Get-Location).Path

# urcă în sus până găsește folderul care conține "wp-content" (adică ...\local-wp)
$ProjectRoot = $PluginDir
while ($ProjectRoot -and -not (Test-Path (Join-Path $ProjectRoot "wp-content"))) {
  $ProjectRoot = Split-Path $ProjectRoot -Parent
}
if (-not $ProjectRoot) { throw "Nu am găsit ProjectRoot (folderul care conține wp-content)." }

$Rel = "wp-content/plugins/posts-generator"
# IMPORTANT: folosim forward slashes pentru tar
$Rel = "wp-content/plugins/posts-generator"

$LocalArchive = Join-Path $env:TEMP "posts-generator.tar.gz"
if (Test-Path $LocalArchive) { Remove-Item $LocalArchive -Force }

Write-Host "Creating archive: $LocalArchive"
Write-Host "Project root: $ProjectRoot"

# rulează tar cu argumente (fără probleme cu spații)
$tarArgs = @(
  "-czf", $LocalArchive,
  "-C",  $ProjectRoot,
  "--exclude=$Rel/node_modules",
  "--exclude=$Rel/.git",
  $Rel
)
& tar @tarArgs

# sanity check: să nu urcăm 29 bytes :)
$size = (Get-Item $LocalArchive).Length
if ($size -lt 5000) {
  throw "Archive looks too small ($size bytes). Check paths."
}

Write-Host "Uploading archive to server..."
scp -i $KeyPath $LocalArchive "${ServerUser}@${ServerIp}:$RemoteArchive"

Write-Host "Deploying inside WordPress container..."

$remoteScript = @'
set -euo pipefail

ARCHIVE="/home/ionut/posts-generator.tar.gz"

CONTAINER="$(docker ps --format '{{.Names}}\t{{.Image}}' | awk '$2 ~ /^wordpress:/ {print $1; exit}')"

if [ -z "$CONTAINER" ]; then
  echo "ERROR: Nu gasesc container WordPress (image wordpress:...)."
  docker ps --format "table {{.Names}}\t{{.Image}}\t{{.Status}}" | sed -n '1,30p'
  exit 1
fi

echo "Using container: $CONTAINER"

docker cp "$ARCHIVE" "$CONTAINER:/tmp/posts-generator.tar.gz"

docker exec "$CONTAINER" bash -lc '
  set -e
  mkdir -p /var/www/html/wp-content/plugins/posts-generator
  find /var/www/html/wp-content/plugins/posts-generator -mindepth 1 -maxdepth 1 -exec rm -rf {} +
  tar -xzf /tmp/posts-generator.tar.gz -C /var/www/html
  chown -R www-data:www-data /var/www/html/wp-content/plugins/posts-generator
  echo "OK: plugin deployed."
'
'@ -replace "`r",""


# rulează scriptul remote prin bash stdin
$RemoteSh = Join-Path $env:TEMP "postgen-remote-deploy.sh"

# forțează LF indiferent de CRLF din editor
$remoteScriptUnix = ($remoteScript -split "`r`n|`n|`r") -join "`n"

# scrie UTF-8 fără BOM + newline final
[IO.File]::WriteAllText($RemoteSh, $remoteScriptUnix + "`n", (New-Object System.Text.UTF8Encoding($false)))

# rulează pe server
Get-Content -Raw $RemoteSh | ssh -i $KeyPath "${ServerUser}@${ServerIp}" "bash -s"

Remove-Item $RemoteSh -Force


Write-Host "DONE. Check: https://postgen.novaweb.ro/wp-admin/plugins.php"

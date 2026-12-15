$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot

function Invoke-Docker {
    & docker @args
    if ($LASTEXITCODE -ne 0) { throw 'Falló un paso de Docker. Revisa el mensaje anterior.' }
}

if (-not (Test-Path -LiteralPath '.env')) { Copy-Item -LiteralPath '.env.example' -Destination '.env' }
Invoke-Docker compose build app
Invoke-Docker compose run --rm --no-deps app composer install --no-interaction --prefer-dist
if (Select-String -LiteralPath '.env' -Pattern '^APP_KEY=\s*$' -Quiet) {
    Invoke-Docker compose run --rm --no-deps app php artisan key:generate
}
if (-not (Select-String -LiteralPath '.env' -Pattern '^JWT_SECRET=.+' -Quiet)) {
    Invoke-Docker compose run --rm --no-deps app php artisan jwt:secret --force
}
Invoke-Docker compose run --rm app php artisan migrate --force
Invoke-Docker compose run --rm app php artisan db:seed --class=UserSeeder --force
Invoke-Docker compose up -d --build
$puerto = (Select-String -LiteralPath '.env' -Pattern '^APP_PORT=(\d+)' | Select-Object -First 1).Matches.Groups[1].Value
if (-not $puerto) { $puerto = '8000' }
Write-Host "Ruleta lista: http://localhost:$puerto"
Write-Host "En la LAN: http://<IP-de-esta-PC>:$puerto (ver la IP con ipconfig)"

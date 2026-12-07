# Pushes this folder to https://github.com/vivekvcr/livewell-wic-demo and prints the demo link.
# Before running: create an EMPTY repository named "livewell-wic-demo" on github.com (Public),
# and make sure Git is installed and you are signed in to GitHub (Git Credential Manager asks once).
# Run from this folder in PowerShell:
#   powershell -ExecutionPolicy Bypass -File .\push-to-github.ps1

$ErrorActionPreference = 'Stop'
Set-Location -Path $PSScriptRoot
if (-not (Test-Path .git)) { git init -b main | Out-Null }
git add -A
git commit -m "Live Well WIC Training sales demo" 2>$null
git remote remove origin 2>$null
git remote add origin https://github.com/vivekvcr/livewell-wic-demo.git
git push -u origin main
Write-Host ''
Write-Host 'Demo link (share this):' -ForegroundColor Green
Write-Host '  https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/vivekvcr/livewell-wic-demo/main/config/blueprint.json' -ForegroundColor Green

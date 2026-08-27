# Starts the three processes the tool needs: API, queue worker, and UI.
#
# Unlike start.bat, this survives the shell that launched it. Processes started
# from an agent or terminal session belong to that session's Windows job object,
# and Windows kills every process in a job when the job closes — which is why the
# servers kept dying between turns. Creating them through WMI parents them to
# WmiPrvSE instead, outside that job, so they keep running until stopped.
#
#   .\start.ps1     start (restarts anything already running)
#   .\stop.ps1      stop
#
# Output goes to .logs\ since there is no console window to watch.

$ErrorActionPreference = 'Stop'

$root = $PSScriptRoot
$logs = Join-Path $root '.logs'
$php  = 'C:\Users\karan\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe'
$npm  = 'C:\Program Files\nodejs\npm.cmd'

if (-not (Test-Path $logs)) { New-Item -ItemType Directory -Path $logs | Out-Null }

& (Join-Path $root 'stop.ps1') | Out-Null

$services = @(
  @{ name = 'api';   port = 8000
     cmd  = "cmd.exe /c cd /d `"$root\backend`" && set PATH=$php;%PATH% && php artisan serve --port=8000 > `"$logs\api.log`" 2>&1" }
  @{ name = 'queue'; port = $null
     cmd  = "cmd.exe /c cd /d `"$root\backend`" && set PATH=$php;%PATH% && php artisan queue:work --tries=3 > `"$logs\queue.log`" 2>&1" }
  @{ name = 'ui';    port = 3000
     cmd  = "cmd.exe /c cd /d `"$root\frontend`" && `"$npm`" run dev > `"$logs\ui.log`" 2>&1" }
)

foreach ($s in $services) {
  $result = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = $s.cmd }
  if ($result.ReturnValue -ne 0) {
    throw "Could not start $($s.name): Win32_Process.Create returned $($result.ReturnValue)"
  }
}

# The UI compiles on first boot, so give it room before declaring failure.
$deadline = (Get-Date).AddSeconds(120)
$pending = $services | Where-Object { $_.port }

while ((Get-Date) -lt $deadline -and $pending) {
  Start-Sleep -Seconds 3
  $pending = $pending | Where-Object {
    -not (Get-NetTCPConnection -LocalPort $_.port -State Listen -ErrorAction SilentlyContinue)
  }
}

foreach ($s in $services) {
  if (-not $s.port) { continue }
  $up = [bool](Get-NetTCPConnection -LocalPort $s.port -State Listen -ErrorAction SilentlyContinue)
  $state = if ($up) { 'listening' } else { "NOT LISTENING - see .logs\$($s.name).log" }
  Write-Host ("{0,-6} {1,-5} {2}" -f $s.name, $s.port, $state)
}

$queueUp = [bool](Get-CimInstance Win32_Process -Filter "Name='php.exe'" |
  Where-Object { $_.CommandLine -like '*queue:work*' })
Write-Host ("{0,-6} {1,-5} {2}" -f 'queue', '-', $(if ($queueUp) { 'running' } else { 'NOT RUNNING - see .logs\queue.log' }))

Write-Host ''
Write-Host 'Open http://localhost:3000   (login: admin@example.com / password)'

# Stops the API, queue worker, and UI started by start.ps1.
#
# Matched by command line rather than by port or PID: the UI spawns child node
# processes of its own, and killing only the port owner leaves those orphaned and
# holding the port. Scoped to this project's path so a dev server for another
# project is never touched.

$root = $PSScriptRoot

$targets = Get-CimInstance Win32_Process |
  Where-Object {
    $_.CommandLine -and
    $_.CommandLine -like "*$root*" -and
    ($_.Name -in @('php.exe', 'node.exe', 'cmd.exe')) -and
    $_.ProcessId -ne $PID
  }

foreach ($t in $targets) {
  Stop-Process -Id $t.ProcessId -Force -ErrorAction SilentlyContinue
}

# Next.js writes its own child into the frontend directory tree, which the path
# match above may miss once it re-execs.
Get-CimInstance Win32_Process -Filter "Name='node.exe'" |
  Where-Object { $_.CommandLine -like "*$root\frontend*" } |
  ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }

Write-Host "Stopped $($targets.Count) process(es)."

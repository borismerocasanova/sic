# Crea una tarea programada de Windows que ejecuta la sincronización cada N minutos.
# Ejecutar en PowerShell como administrador:  .\instalar-tarea-windows.ps1 -Minutos 15
# Facturas:  .\instalar-tarea-windows.ps1 -Minutos 10 -Nombre "SIC Facturas" -Archivo sic_facturas.py
# Arqueos:   .\instalar-tarea-windows.ps1 -Minutos 30 -Nombre "SIC Arqueos" -Archivo sic_arqueos.py
param(
    [int]$Minutos = 15,
    [string]$Python = "python",
    [string]$Nombre = "SIC Sincronizacion",
    [string]$Archivo = "sic_sync.py",   # sic_sync.py (productos y stock), sic_facturas.py (facturas) o sic_arqueos.py (cierres de caja)
    [string]$Argumentos = ""
)
$carpeta = Split-Path -Parent $MyInvocation.MyCommand.Path
$script = Join-Path $carpeta $Archivo
if (-not (Test-Path (Join-Path $carpeta "config.ini"))) { Write-Error "Cree primero config.ini (copie config.ejemplo.ini)."; exit 1 }

$accion = New-ScheduledTaskAction -Execute $Python -Argument ("`"$script`" " + $Argumentos).Trim() -WorkingDirectory $carpeta
$disparador = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes $Minutos)
$config = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 30) -MultipleInstances IgnoreNew
Register-ScheduledTask -TaskName $Nombre -Action $accion -Trigger $disparador -Settings $config -Description "Sincroniza productos y stock desde SQL Anywhere hacia SIC ERP" -Force | Out-Null
Write-Host "Tarea '$Nombre' creada: se ejecuta cada $Minutos minutos. Para probarla ahora: Start-ScheduledTask -TaskName '$Nombre'"

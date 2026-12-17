param(
    [Parameter(Mandatory = $true)][string]$Php,
    [Parameter(Mandatory = $true)][string]$ProjectDir,
    [Parameter(Mandatory = $true)][string]$PidFile,
    [Parameter(Mandatory = $true)][string]$LogOut,
    [Parameter(Mandatory = $true)][string]$LogErr
)

$ErrorActionPreference = 'Continue'
while ($true) {
    try {
        $process = Start-Process -FilePath $Php -ArgumentList 'think face:worker' -WorkingDirectory $ProjectDir -WindowStyle Hidden -PassThru -RedirectStandardOutput $LogOut -RedirectStandardError $LogErr
        Set-Content -LiteralPath $PidFile -Value $process.Id -Encoding ascii
        $process.WaitForExit()
    } catch {
    }
    Start-Sleep -Seconds 3
}

param([ValidateSet('Start', 'Stop')][string]$Action = 'Start')

$ErrorActionPreference = 'Stop'
$base = Join-Path $env:LOCALAPPDATA 'TangkuaiDev'
$php = Join-Path $base 'php\php.exe'
$bin = Join-Path $base 'mysql-5.7.44-winx64\bin'
$mysql = Join-Path $bin 'mysqld.exe'
$admin = Join-Path $base 'private\admin.ini'
$webPid = Join-Path $base 'web.pid'
$redisBin = Join-Path $base 'Redis-8.12.2-Windows-x64-msys2'
$redisExe = Join-Path $redisBin 'redis-server.exe'
$redisDir = Join-Path $base 'private\redis'
$redisPid = Join-Path $redisDir 'process.pid'
$api = 'http://127.0.0.1:8000/api'
$guardExe = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$workerGuardScript = Join-Path $PSScriptRoot 'dev-worker.ps1'
$workerGuardPid = Join-Path $base 'face-worker-guard.pid'
$workerPid = Join-Path $base 'face-worker.pid'
$logDir = Join-Path $base 'logs'

# 对照监听地址、进程路径和 PID 文件，避免误停其他项目的服务。
function Get-ProjectListener([int]$Port, [string]$Executable, [string]$PidFile) {
    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue |
        Where-Object { $_.LocalAddress -in '127.0.0.1','0.0.0.0','::' })
    if (!$listeners.Count) { return }
    $owner = Get-Process -Id $listeners[0].OwningProcess
    if ($listeners.Count -ne 1 -or $listeners[0].LocalAddress -notin '127.0.0.1','0.0.0.0' -or
        $owner.Path -ne $Executable -or !(Test-Path -LiteralPath $PidFile) -or
        $owner.Id -ne [int](Get-Content -LiteralPath $PidFile -TotalCount 1)) {
        throw "端口 $Port 已被其他服务占用，未操作该服务。"
    }
    return $owner
}

function Wait-ProjectListener($Process, [int]$Port) {
    for ($i = 0; $i -lt 100; $i++) {
        if ($Process.HasExited) { break }
        if ([Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port -contains $Port) {
            return
        }
        Start-Sleep -Milliseconds 200
    }
    throw "端口 $Port 启动失败，请检查 $base 下的日志。"
}

function Get-LiveProcess([string]$PidFile, [string]$Executable, [string]$CommandPattern) {
    if (!(Test-Path -LiteralPath $PidFile)) { return $null }
    $id = 0
    if (![int]::TryParse((Get-Content -LiteralPath $PidFile -TotalCount 1), [ref]$id)) { return $null }
    $process = Get-Process -Id $id -ErrorAction SilentlyContinue
    if (!$process -or $process.Path -ne $Executable) { return $null }
    if ($CommandPattern) {
        $info = Get-CimInstance Win32_Process -Filter "ProcessId = $id" -ErrorAction SilentlyContinue
        if (!$info -or $info.CommandLine -notmatch $CommandPattern) { return $null }
    }
    return $process
}

function Get-WorkerGuardian {
    return Get-LiveProcess $workerGuardPid $guardExe 'dev-worker\.ps1'
}

function Get-Worker {
    return Get-LiveProcess $workerPid $php 'face:worker'
}

$db = Get-ProjectListener 3306 $mysql "$base\private\mysql.pid"
$redis = Get-ProjectListener 6379 $redisExe $redisPid
$web = Get-ProjectListener 8000 $php $webPid
if ($Action -eq 'Stop') {
    $guardian = Get-WorkerGuardian
    if ($guardian) {
        Stop-Process -InputObject $guardian -Force -ErrorAction SilentlyContinue
        try { [void]$guardian.WaitForExit(5000) } catch {}
    }
    for ($i = 0; $i -lt 3; $i++) {
        $worker = Get-Worker
        if (!$worker) { break }
        Stop-Process -InputObject $worker -Force -ErrorAction SilentlyContinue
        try { [void]$worker.WaitForExit(5000) } catch {}
    }
    Remove-Item -LiteralPath $workerPid, $workerGuardPid -ErrorAction SilentlyContinue
    if ($web) {
        Stop-Process -InputObject $web
        if (!$web.WaitForExit(5000)) { throw 'PHP 未能停止。' }
    }
    if ($db) {
        & "$bin\mysqladmin.exe" "--defaults-file=$admin" shutdown
        if ($LASTEXITCODE -ne 0 -or !$db.WaitForExit(30000)) { throw 'MySQL 未能正常关闭。' }
    }
    if ($redis) {
        $prior = $env:REDISCLI_AUTH
        try {
            $line = Get-Content -LiteralPath "$redisDir\redis.conf" | Where-Object { $_ -match '^requirepass ' }
            $env:REDISCLI_AUTH = $line.Substring(12).Trim()
            & "$redisBin\redis-cli.exe" -h 127.0.0.1 -p 6379 shutdown nosave
            if (!$redis.WaitForExit(10000)) { throw 'Redis 未能正常关闭。' }
        } finally { $env:REDISCLI_AUTH = $prior }
    }
    Write-Host 'PHP、面诊队列、MySQL 和 Redis 已停止。业务数据已保留，下次进入需重新登录。'
    exit 0
}

foreach ($file in @($php, $mysql, "$base\my.ini", $admin, $redisExe, "$redisDir\redis.conf", "$PSScriptRoot\.env", "$PSScriptRoot\vendor\autoload.php", $workerGuardScript)) {
    if (!(Test-Path -LiteralPath $file -PathType Leaf)) { throw "缺少文件 $file" }
}
if (!$redis) {
    $redis = Start-Process -FilePath $redisExe -ArgumentList 'redis.conf' -WorkingDirectory $redisDir -WindowStyle Hidden -PassThru -RedirectStandardError "$redisDir\stderr.log" -RedirectStandardOutput "$redisDir\stdout.log"
    Set-Content -LiteralPath $redisPid -Value $redis.Id -Encoding ascii
    Wait-ProjectListener $redis 6379
}
if (!$db) {
    $db = Start-Process -FilePath $mysql -ArgumentList "--defaults-file=""$base\my.ini""" -WorkingDirectory $base -WindowStyle Hidden -PassThru
    Wait-ProjectListener $db 3306
}
if (!$web) {
    $web = Start-Process -FilePath $php -WorkingDirectory $PSScriptRoot -WindowStyle Hidden -PassThru -ArgumentList '-S 0.0.0.0:8000 -t public public/router.php' -RedirectStandardError "$base\logs\web.log" -RedirectStandardOutput "$base\logs\web-output.log"
    Set-Content -LiteralPath $webPid -Value $web.Id -Encoding ascii
    Wait-ProjectListener $web 8000
}
foreach ($path in 'health', 'ready', 'c/home') {
    $result = Invoke-RestMethod -Uri "$api/$path" -TimeoutSec 8
    if ($result.code -ne 0 -or !$result.request_id) { throw "接口检查失败 $api/$path" }
    Write-Host "通过  $api/$path"
}
if (!(Test-Path -LiteralPath $logDir)) { New-Item -ItemType Directory -Path $logDir | Out-Null }
$guardian = Get-WorkerGuardian
$worker = Get-Worker
if ($guardian -and !$worker) {
    for ($i = 0; $i -lt 25 -and !$worker; $i++) {
        Start-Sleep -Milliseconds 200
        $worker = Get-Worker
    }
    if (!$worker) {
        Stop-Process -InputObject $guardian -Force -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath $workerGuardPid -ErrorAction SilentlyContinue
        $guardian = $null
    }
}
if (!$guardian) {
    if ($worker) {
        Stop-Process -InputObject $worker -Force -ErrorAction SilentlyContinue
        try { [void]$worker.WaitForExit(5000) } catch {}
        Remove-Item -LiteralPath $workerPid -ErrorAction SilentlyContinue
    }
    $arguments = '-NoProfile -ExecutionPolicy Bypass -File "' + $workerGuardScript + '" -Php "' + $php + '" -ProjectDir "' + $PSScriptRoot + '" -PidFile "' + $workerPid + '" -LogOut "' + (Join-Path $logDir 'face-worker.log') + '" -LogErr "' + (Join-Path $logDir 'face-worker-error.log') + '"'
    $guardian = Start-Process -FilePath $guardExe -ArgumentList $arguments -WindowStyle Hidden -PassThru
    Set-Content -LiteralPath $workerGuardPid -Value $guardian.Id -Encoding ascii
    for ($i = 0; $i -lt 50 -and !$worker; $i++) {
        Start-Sleep -Milliseconds 200
        $worker = Get-Worker
    }
    if (!$worker) { throw '面诊队列进程启动失败，请检查日志。' }
}
Write-Host '面诊队列进程已启动（随后端自动守护）。'
Write-Host '后台服务已启动，可以关闭本窗口。'

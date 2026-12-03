param([string]$Go = 'go')

$ErrorActionPreference = 'Stop'
$goCommand = (Get-Command $Go -CommandType Application).Source
$output = Join-Path (Split-Path -Parent $PSScriptRoot) 'runtime'
$variables = @('GOOS', 'GOARCH', 'GOARM', 'GOAMD64', 'GOARM64', 'CGO_ENABLED')
$original = @{}
foreach ($variable in $variables) {
    $original[$variable] = [Environment]::GetEnvironmentVariable($variable, 'Process')
}

$targets = @(
    @{OS = 'windows'; Arch = 'amd64'; File = 'windows-amd64.exe'},
    @{OS = 'linux'; Arch = 'amd64'; File = 'linux-amd64'},
    @{OS = 'linux'; Arch = 'arm64'; File = 'linux-arm64'},
    @{OS = 'linux'; Arch = 'arm'; File = 'linux-arm'}
)

New-Item -ItemType Directory -Path $output -Force | Out-Null
Push-Location $PSScriptRoot
try {
    $env:CGO_ENABLED = '0'
    $env:GOARM = '7,hardfloat'
    $env:GOAMD64 = 'v1'
    $env:GOARM64 = 'v8.0'
    foreach ($target in $targets) {
        $env:GOOS = $target.OS
        $env:GOARCH = $target.Arch
        & $goCommand build -buildvcs=false -trimpath -ldflags '-s -w' -o (Join-Path $output $target.File) .
        if ($LASTEXITCODE -ne 0) { throw "MQTT transport build failed for $($target.File)." }
    }

    $goRoot = & $goCommand env GOROOT
    if ($LASTEXITCODE -ne 0) { throw 'Go installation path is unavailable.' }
    Copy-Item -LiteralPath (Join-Path $goRoot 'LICENSE') -Destination (Join-Path $output 'GO-LICENSE')
    Copy-Item -LiteralPath (Join-Path $goRoot 'PATENTS') -Destination (Join-Path $output 'GO-PATENTS')
    $webSocketModule = & $goCommand list -m -f '{{.Dir}}' github.com/coder/websocket
    if ($LASTEXITCODE -ne 0) { throw 'WebSocket module path is unavailable.' }
    Copy-Item -LiteralPath (Join-Path $webSocketModule 'LICENSE.txt') -Destination (Join-Path $output 'CODER-WEBSOCKET-LICENSE')
} finally {
    Pop-Location
    foreach ($variable in $variables) {
        [Environment]::SetEnvironmentVariable($variable, $original[$variable], 'Process')
    }
}

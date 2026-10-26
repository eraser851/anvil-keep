# sync-shared.ps1 - Anvil Keep's pinned copy of the shared packages (plan decision K1)
# (Windows PowerShell 5.1 or newer).
#
# Keep runs on the platform that Anvil Books builds: packages/core, packages/platform
# (with its desktop/ folder) and packages/ui. They are made and changed in Anvil Books
# only. Keep holds a byte-for-byte copy of them at one Books commit, and
# packages/SHARED.lock records that commit and the SHA-256 of every file.
#
# Usage:
#   powershell -NoProfile -File scripts\sync-shared.ps1 -Commit REV [-Books DIR]
#       Copy the three packages from the Anvil Books repository at REV (a commit, tag or
#       branch, read from git: never from Books' working tree), replacing Keep's copy, and
#       write packages/SHARED.lock. DIR is Books' repository (default: ..\anvil-books
#       beside this repository). Then it checks the copy, as -Check does.
#   powershell -NoProfile -File scripts\sync-shared.ps1 -Check
#       Check Keep's copy against packages/SHARED.lock: every file it lists must be there
#       with the same SHA-256, and there must be no other file in the three packages.
#
# Output:  "changed:", "missing:" or "extra:" lines for the files that differ, then
#          PASS: or FAIL:. The sync also prints what it copied.
# Exit codes: 0 the copy matches the lock, 1 it does not, 2 usage or setup error
#             (unknown option, no lock, git missing, REV not found in Books).
# Behaves like sync-shared.sh: same options, same lock file, same output.
#
# A file in the three packages is never edited in Keep. A change is made in Anvil Books,
# committed there, and then brought in with -Commit.

[CmdletBinding()]
param(
    [switch]$Check,
    [string]$Commit = '',
    [string]$Books = ''
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

$Packages = @('core', 'platform', 'ui')
$LockRel = 'packages/SHARED.lock'
$Root = Split-Path -Parent $PSScriptRoot
$Utf8 = New-Object System.Text.UTF8Encoding($false)

function Stop-Setup([string]$Message) {
    [Console]::Error.WriteLine('ERROR: ' + $Message)
    exit 2
}

function Stop-Usage {
    [Console]::Error.WriteLine('Usage: powershell -NoProfile -File scripts\sync-shared.ps1 -Commit REV [-Books DIR]')
    [Console]::Error.WriteLine('       powershell -NoProfile -File scripts\sync-shared.ps1 -Check')
    exit 2
}

if (-not $Check -and $Commit -eq '') { Stop-Usage }
if ($Check -and $Commit -ne '') {
    [Console]::Error.WriteLine('ERROR: use -Check or -Commit, not both.')
    Stop-Usage
}

$GitCommand = Get-Command git -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
if ($null -eq $GitCommand) { Stop-Setup 'git is not on PATH.' }
$Git = $GitCommand.Source

# Runs git with the arguments given and returns what it printed, read as UTF-8 text
# (PowerShell's own capture would decode it with the console's code page and split it
# into lines). With -Target, the output goes into that file byte for byte instead.
function Invoke-Git {
    param([string[]]$Arguments, [string]$Target = '', [switch]$AllowFailure)

    $info = New-Object System.Diagnostics.ProcessStartInfo
    $info.FileName = $Git
    $info.Arguments = (($Arguments | ForEach-Object { '"' + ($_ -replace '"', '\"') + '"' }) -join ' ')
    $info.UseShellExecute = $false
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    $info.CreateNoWindow = $true
    if ($Target -eq '') { $info.StandardOutputEncoding = $Utf8 }

    $process = [System.Diagnostics.Process]::Start($info)
    $errors = $process.StandardError.ReadToEndAsync()
    $text = ''
    if ($Target -eq '') {
        $text = $process.StandardOutput.ReadToEnd()
    } else {
        $stream = [System.IO.File]::Create($Target)
        try { $process.StandardOutput.BaseStream.CopyTo($stream) } finally { $stream.Dispose() }
    }
    $process.WaitForExit()
    $null = $errors.Result

    if ($process.ExitCode -ne 0) {
        if ($AllowFailure) { return $null }
        Stop-Setup ('git ' + ($Arguments -join ' ') + ' failed.')
    }
    return $text
}

function Get-Sha256([string]$Relative) {
    $path = Join-Path $Root $Relative
    return (Get-FileHash -Algorithm SHA256 -LiteralPath $path).Hash.ToLowerInvariant()
}

function Sort-Ordinal([string[]]$Items) {
    $array = [string[]]@($Items)
    [Array]::Sort($array, [StringComparer]::Ordinal)
    return ,$array
}

# The files of the three packages in this repository, relative to the root with forward
# slashes, in byte order: what git would commit (tracked files that exist, and new files
# that are not ignored), or every file when this is not a git working tree.
function Get-LocalFiles {
    $paths = New-Object 'System.Collections.Generic.HashSet[string]' ([StringComparer]::Ordinal)
    $inside = Invoke-Git @('-C', $Root, 'rev-parse', '--is-inside-work-tree') -AllowFailure
    if ($null -ne $inside -and $inside.Trim() -eq 'true') {
        $arguments = @('-C', $Root, 'ls-files', '-z', '--cached', '--others', '--exclude-standard', '--') + @($Packages | ForEach-Object { 'packages/' + $_ })
        $listing = Invoke-Git $arguments
        foreach ($path in $listing.Split([char]0)) {
            if ($path -ne '' -and (Test-Path -LiteralPath (Join-Path $Root $path) -PathType Leaf)) { $null = $paths.Add($path) }
        }
    } else {
        foreach ($package in $Packages) {
            $folder = Join-Path (Join-Path $Root 'packages') $package
            if (-not (Test-Path -LiteralPath $folder -PathType Container)) { continue }
            Get-ChildItem -LiteralPath $folder -Recurse -File -Force | ForEach-Object {
                $null = $paths.Add($_.FullName.Substring($Root.Length + 1).Replace('\', '/'))
            }
        }
    }
    $array = New-Object 'string[]' $paths.Count
    $paths.CopyTo($array)
    [Array]::Sort($array, [StringComparer]::Ordinal)
    return ,$array
}

# Compares the three packages with the lock. Prints the differences and PASS: or FAIL:.
# Returns 0 when they match, 1 when they do not.
function Invoke-Check {
    $lock = Join-Path $Root $LockRel
    if (-not (Test-Path -LiteralPath $lock -PathType Leaf)) {
        Stop-Setup ($LockRel + ' does not exist. Make it with: powershell -NoProfile -File scripts\sync-shared.ps1 -Commit REV')
    }

    $commitLine = ''
    $source = ''
    $count = ''
    $expected = @{}
    $listed = New-Object 'System.Collections.Generic.List[string]'
    $number = 0

    foreach ($raw in [System.IO.File]::ReadAllLines($lock, $Utf8)) {
        $number++
        $line = $raw.TrimEnd("`r")
        if ($line -eq '' -or $line.StartsWith('#')) { continue }
        if ($line.StartsWith('source ')) { $source = $line.Substring(7); continue }
        if ($line.StartsWith('commit ')) { $commitLine = $line.Substring(7); continue }
        if ($line.StartsWith('files ')) { $count = $line.Substring(6); continue }
        $match = [regex]::Match($line, '^([0-9a-f]{64})  (packages/(core|platform|ui)/.+)$')
        if (-not $match.Success) {
            Stop-Setup ($LockRel + ' line ' + $number + ' cannot be read. The lock is written by this script; make it again with -Commit.')
        }
        $path = $match.Groups[2].Value
        if ($expected.ContainsKey($path)) { Stop-Setup ($LockRel + ' line ' + $number + ' lists ' + $path + ' twice.') }
        $expected[$path] = $match.Groups[1].Value
        $listed.Add($path)
    }

    if ($commitLine -notmatch '^[0-9a-f]{40}$') { Stop-Setup ($LockRel + ' names no commit. Make it again with -Commit.') }
    if ($listed.Count -eq 0) { Stop-Setup ($LockRel + ' lists no files. Make it again with -Commit.') }
    if ($count -ne '' -and $count -ne [string]$listed.Count) {
        Stop-Setup ($LockRel + ' says it lists ' + $count + ' files, but it lists ' + $listed.Count + '. Make it again with -Commit.')
    }

    $local = @{}
    $changed = New-Object 'System.Collections.Generic.List[string]'
    $missing = New-Object 'System.Collections.Generic.List[string]'
    $extra = New-Object 'System.Collections.Generic.List[string]'

    foreach ($path in (Get-LocalFiles)) {
        $local[$path] = $true
        if ($expected.ContainsKey($path)) {
            if ((Get-Sha256 $path) -ne $expected[$path]) { $changed.Add($path) }
        } else {
            $extra.Add($path)
        }
    }
    foreach ($path in $listed) {
        if (-not $local.ContainsKey($path)) { $missing.Add($path) }
    }

    foreach ($path in $changed) { Write-Output ('changed: ' + $path) }
    foreach ($path in $missing) { Write-Output ('missing: ' + $path) }
    foreach ($path in $extra) { Write-Output ('extra: ' + $path) }

    $problems = $changed.Count + $missing.Count + $extra.Count
    $name = if ($source -ne '') { $source } else { 'anvil-books' }
    $from = $name + ' ' + $commitLine.Substring(0, 7)

    if ($problems -gt 0) {
        Write-Output ('FAIL: ' + $problems + ' files in packages/core, packages/platform and packages/ui differ from ' + $LockRel + ' (' + $from + '): ' +
            $changed.Count + ' changed, ' + $missing.Count + ' missing, ' + $extra.Count + ' extra. ' +
            'These packages are never edited in Keep: make the change in Anvil Books, commit it there, ' +
            'then run: bash scripts/sync-shared.sh --commit <that commit>')
        return 1
    }

    Write-Output ('PASS: ' + $listed.Count + ' files in packages/core, packages/platform and packages/ui match ' + $LockRel + ' (' + $from + ').')
    return 0
}

if ($Check) {
    $code = 0
    Invoke-Check | ForEach-Object { if ($_ -is [int]) { $code = $_ } else { Write-Host $_ } }
    exit $code
}

# ---- sync ---------------------------------------------------------------------

if ($Books -eq '') { $Books = Join-Path (Split-Path -Parent $Root) 'anvil-books' }
if (-not (Test-Path -LiteralPath $Books -PathType Container)) {
    Stop-Setup ('the Anvil Books repository is not at ' + $Books + '. Give its folder with -Books DIR.')
}
$Books = (Resolve-Path -LiteralPath $Books).ProviderPath
if ($null -eq (Invoke-Git @('-C', $Books, 'rev-parse', '--git-dir') -AllowFailure)) { Stop-Setup ($Books + ' is not a git repository.') }

$resolved = Invoke-Git @('-C', $Books, 'rev-parse', '--verify', '--quiet', ($Commit + '^{commit}')) -AllowFailure
if ($null -eq $resolved -or $resolved.Trim() -notmatch '^[0-9a-f]{40}$') { Stop-Setup ('"' + $Commit + '" is not a commit in ' + $Books + '.') }
$Full = $resolved.Trim()
$Short = $Full.Substring(0, 7)

$Stage = Join-Path (Join-Path $Root 'packages') ('.sync-shared-' + $PID)
if (Test-Path -LiteralPath $Stage) { Remove-Item -LiteralPath $Stage -Recurse -Force }
New-Item -ItemType Directory -Path $Stage | Out-Null

try {
    # Every file of the three packages at that commit, with git's own bytes (cat-file
    # applies no line-ending or export filter), so the copy is exactly what Books committed.
    $arguments = @('-C', $Books, 'ls-tree', '-r', '-z', '--full-tree', $Full, '--') + @($Packages | ForEach-Object { 'packages/' + $_ })
    $listing = Invoke-Git $arguments
    $seen = @{}
    $files = 0

    foreach ($entry in $listing.Split([char]0)) {
        if ($entry -eq '') { continue }
        $tab = $entry.IndexOf("`t")
        $meta = $entry.Substring(0, $tab).Split(' ')
        $path = $entry.Substring($tab + 1)
        if ($meta[0] -ne '100644' -and $meta[0] -ne '100755') {
            Stop-Setup ($path + ' in ' + $Books + ' at ' + $Short + ' is not a plain file (mode ' + $meta[0] + '). Only plain files are copied.')
        }
        if ($meta[1] -ne 'blob') { Stop-Setup ($path + ' in ' + $Books + ' at ' + $Short + ' is not a file.') }
        $seen[$path.Split('/')[1]] = $true
        $target = Join-Path $Stage ($path.Replace('/', '\'))
        $folder = Split-Path -Parent $target
        if (-not (Test-Path -LiteralPath $folder)) { New-Item -ItemType Directory -Path $folder -Force | Out-Null }
        $null = Invoke-Git @('-C', $Books, 'cat-file', 'blob', $meta[2]) -Target $target
        $files++
    }

    foreach ($package in $Packages) {
        if (-not $seen.ContainsKey($package)) { Stop-Setup ('packages/' + $package + ' is not in ' + $Books + ' at ' + $Short + '.') }
    }

    # Replace Keep's copy: the old folders go, the new ones take their place.
    foreach ($package in $Packages) {
        $destination = Join-Path (Join-Path $Root 'packages') $package
        if (Test-Path -LiteralPath $destination) { Remove-Item -LiteralPath $destination -Recurse -Force }
        Move-Item -LiteralPath (Join-Path (Join-Path $Stage 'packages') $package) -Destination $destination
    }
} finally {
    if (Test-Path -LiteralPath $Stage) { Remove-Item -LiteralPath $Stage -Recurse -Force }
}

# The lock: the commit and every file's SHA-256, in byte order of the path.
$synced = @()
foreach ($package in $Packages) {
    Get-ChildItem -LiteralPath (Join-Path (Join-Path $Root 'packages') $package) -Recurse -File -Force | ForEach-Object {
        $synced += $_.FullName.Substring($Root.Length + 1).Replace('\', '/')
    }
}
$synced = Sort-Ordinal $synced
if ($synced.Count -ne $files) { Stop-Setup ('copied ' + $files + ' files but found ' + $synced.Count + '.') }

$builder = New-Object System.Text.StringBuilder
$null = $builder.Append("# Anvil Keep's copy of the shared packages from Anvil Books (plan decision K1).`n")
$null = $builder.Append("# Written by scripts/sync-shared.sh (or sync-shared.ps1). Do not edit this file, or any file it`n")
$null = $builder.Append("# lists: change the packages in Anvil Books, commit there, then sync again at that commit.`n")
$null = $builder.Append("# CI runs scripts/sync-shared.sh --check, which fails on a file that differs, is missing or is extra.`n")
$null = $builder.Append("source anvil-books`n")
$null = $builder.Append('commit ' + $Full + "`n")
$null = $builder.Append('files ' + $synced.Count + "`n")
foreach ($path in $synced) { $null = $builder.Append((Get-Sha256 $path) + '  ' + $path + "`n") }

$lockPath = Join-Path $Root $LockRel
[System.IO.File]::WriteAllText($lockPath + '.tmp', $builder.ToString(), $Utf8)
Move-Item -LiteralPath ($lockPath + '.tmp') -Destination $lockPath -Force

Write-Host ('Copied ' + $synced.Count + ' files of packages/core, packages/platform and packages/ui from Anvil Books at ' + $Short + ', and wrote ' + $LockRel + '.')
$code = 0
Invoke-Check | ForEach-Object { if ($_ -is [int]) { $code = $_ } else { Write-Host $_ } }
exit $code

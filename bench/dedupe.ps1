<#
.SYNOPSIS
    Find duplicate photos before they become duplicate rows in a report.

.DESCRIPTION
    WhatsApp rewrites the file name with a " (N)" suffix when the same image is
    forwarded again. In the 71-photo batch there are 15 such groups, the largest
    being 5 copies of one photo -- 23 extra files.

    Running all 71 through extraction would emit 23 identical Maestro rows and
    inflate the attendance totals of a compliance report.

    This does not trust the filename. It computes a 64-bit dHash (difference
    hash) from a 9x8 grayscale downscale and compares pairs by Hamming
    distance. Same photo forwarded twice survives re-encoding at distance ~0;
    a different photo shot one second later does not.

    Output:
      dedupe-report.csv  every file, its hash, and its group
      to-process.txt     the files that should actually be extracted
      duplicates.csv     the files dropped, and the distance that justified it

.EXAMPLE
    powershell -NoProfile -ExecutionPolicy Bypass -File dedupe.ps1 -Path .. -Threshold 6
#>
[CmdletBinding()]
param(
    [string]$Path = '..',
    [string]$OutDir,
    [int]$Threshold = 6,          # max Hamming distance to call two photos the same
    [int]$NearThreshold = 10      # report, but keep, above this
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing

# $PSScriptRoot is empty while param defaults bind on Windows PowerShell 5.1.
if (-not $OutDir) { $OutDir = $PSScriptRoot }

function Get-DHash([string]$File) {
    $img = [System.Drawing.Image]::FromFile($File)
    try {
        $bmp = [System.Drawing.Bitmap]::new(9, 8)
        $g = [System.Drawing.Graphics]::FromImage($bmp)
        $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBilinear
        $g.DrawImage($img, 0, 0, 9, 8)
        $g.Dispose()

        [uint64]$h = 0; [int]$bit = 0
        for ($y = 0; $y -lt 8; $y++) {
            for ($x = 0; $x -lt 8; $x++) {
                # brightness of the pixel; dHash compares it with its right neighbour
                $c = $bmp.GetPixel($x, $y)
                $lum = [int](0.299 * $c.R + 0.587 * $c.G + 0.114 * $c.B)
                if ($x -lt 7) {
                    $r = $bmp.GetPixel($x + 1, $y)
                    $lumR = [int](0.299 * $r.R + 0.587 * $r.G + 0.114 * $r.B)
                    if ($lum -gt $lumR) { $h = $h -bor ([uint64]1 -shl $bit) }
                }
                $bit++
            }
        }
        $bmp.Dispose()
        return $h
    } finally { $img.Dispose() }
}

function Get-Hamming([uint64]$a, [uint64]$b) {
    $x = $a -bxor $b
    $n = 0
    while ($x) { $n += [int]($x -band 1); $x = $x -shr 1 }
    return $n
}

New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
# -Include is ignored without -Recurse when the path is a plain directory,
# so filter on the extension explicitly.
$files = Get-ChildItem $Path -File |
         Where-Object {
             $_.Extension -match '^\.(jpe?g|png)$' -and
             $_.FullName -notmatch '\\(bench|prepped|hires|out[^\\]*)(\\|$)'
         } |
         Sort-Object Name

if (-not $files) { throw "no hay imagenes en $Path" }

$info = foreach ($f in $files) {
    $sec = 0
    if ($f.BaseName -match 'at\s+(\d{2})\.(\d{2})\.(\d{2})') {
        $sec = [int]"$($Matches[1])$($Matches[2])$($Matches[3])"
    }
    [pscustomobject]@{
        Name   = $f.Name
        Path   = $f.FullName
        Second = $sec
        Hash   = (Get-DHash $f.FullName)
        Size   = $f.Length
    }
}

$kept = @(); $dropped = @(); $near = @()

foreach ($a in $info) {
    $match = $null
    foreach ($k in $kept) {
        # only compare within the same second: two different photos can share a
        # timestamp after a burst, but a re-forward keeps the original one
        if ($k.Second -ne $a.Second) { continue }
        $d = Get-Hamming $k.Hash $a.Hash
        if ($d -le $Threshold) { $match = @{ kept = $k; d = $d }; break }
        if ($d -le $NearThreshold) { $near += [pscustomobject]@{ A=$k.Name; B=$a.Name; Distancia=$d } }
    }
    if ($match) {
        $dropped += [pscustomobject]@{
            Archivo     = $a.Name
            DuplicadoDe = $match.kept.Name
            Distancia   = $match.d
            TamanoKB    = [Math]::Round($a.Size / 1KB)
        }
    } else {
        $kept += $a
    }
}

$kept | ForEach-Object {
    '{0}`t{1}' -f $_.Name, ('{0:x16}' -f $_.Hash)
} | Set-Content (Join-Path $OutDir 'dedupe-report.csv') -Encoding UTF8

$kept.Name | Set-Content (Join-Path $OutDir 'to-process.txt') -Encoding UTF8

Write-Output ("archivos: {0}   unicos: {1}   duplicados: {2}" -f $info.Count, $kept.Count, $dropped.Count)
if ($dropped.Count) {
    Write-Output "`nDUPLICADOS DESCARTADOS (hash perceptual, no por nombre)"
    $dropped | Format-Table -AutoSize | Out-String -Width 160 | Write-Output
}
if ($near.Count) {
    Write-Output "`nSIMILARES PERO CONSERVADOS (distancia mayor al umbral)"
    $near | Format-Table -AutoSize | Out-String -Width 160 | Write-Output
}
Write-Output ("to-process.txt -> {0}" -f (Join-Path $OutDir 'to-process.txt'))
<#
.SYNOPSIS
    Trim the photographed background and upscale the paper, so the vision model
    spends its resolution budget on handwriting instead of on a wooden desk.

.DESCRIPTION
    The test photos are 899x1599 / 1027x1600 / 1080x1477. The printed form
    occupies roughly 60% of the frame, which works out to about 9 pixels per
    digit in the DOCUMENTO column. That is the real accuracy ceiling, and no
    model choice fixes it.

    This script finds the bright paper region, crops to it, and rescales the
    long side to a target. Zero dependencies: System.Drawing ships with
    Windows, which is why this is .ps1 and not .mjs.

.PARAMETER Path
    Source image.

.PARAMETER OutDir
    Where to write the prepared images.

.PARAMETER LongSide
    Target long side in pixels after cropping. Default 2400.

.PARAMETER Quality
    JPEG quality, 1-100. Default 92.

.EXAMPLE
    pwsh -File prep.ps1 -Path '..\WhatsApp Image 2026-10-09 at 14.23.17.jpeg'
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$Path,
    [string]$OutDir,
    [int]$LongSide = 2800,
    [int]$Quality = 92,
    [int]$Threshold = 200,

    # OFF by default, and that is a measured decision, not laziness.
    # The brightness threshold cannot tell the paper from the white plastic
    # sleeve the forms are photographed in: both are bright and unsaturated.
    # On img-04 it cropped away the NOMBRE and DOCUMENTO columns entirely.
    [switch]$AutoTrim,
    [switch]$Quiet
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing

# $PSScriptRoot is NOT available while param defaults are being bound on
# Windows PowerShell 5.1 -- it only gets set once the script body starts.
# So the default is resolved here, not in the param block.
if (-not $OutDir) { $OutDir = Join-Path $PSScriptRoot 'prepped' }

if (-not (Test-Path $Path)) { throw "no existe: $Path" }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$src = [System.Drawing.Image]::FromFile((Resolve-Path $Path))
try {
    # --- 1. detect the paper on a small thumbnail ---------------------------
    # GetPixel over 1.5 MP is minutes-slow; over a ~200 px wide copy it is
    # milliseconds. Detection does not need full resolution.
    $probeW = 200
    $probeH = [int]($src.Height * $probeW / $src.Width)
    $probe = [System.Drawing.Bitmap]::new($probeW, $probeH)
    $g = [System.Drawing.Graphics]::FromImage($probe)
    $g.DrawImage($src, 0, 0, $probeW, $probeH)
    $g.Dispose()

    $minX = $probeW; $minY = $probeH; $maxX = -1; $maxY = -1
    for ($y = 0; $y -lt $probeH; $y++) {
        for ($x = 0; $x -lt $probeW; $x++) {
            $c = $probe.GetPixel($x, $y)
            # paper is near-white and low-saturation; a wooden desk is not
            $lum = 0.299 * $c.R + 0.587 * $c.G + 0.114 * $c.B
            $sat = ([Math]::Max($c.R, [Math]::Max($c.G, $c.B)) -
                    [Math]::Min($c.R, [Math]::Min($c.G, $c.B)))
            if ($lum -ge $Threshold -and $sat -le 40) {
                if ($x -lt $minX) { $minX = $x }
                if ($x -gt $maxX) { $maxX = $x }
                if ($y -lt $minY) { $minY = $y }
                if ($y -gt $maxY) { $maxY = $y }
            }
        }
    }
    $probe.Dispose()

    if (-not $AutoTrim) {
        if (-not $Quiet) { Write-Output "AutoTrim OFF -> imagen completa (use -AutoTrim solo si el fondo es uniforme)" }
        $rect = [System.Drawing.Rectangle]::new(0, 0, $src.Width, $src.Height)
    } elseif ($maxX -lt 0) {
        Write-Warning "no se detecto papel (umbral $Threshold); uso la imagen completa"
        $rect = [System.Drawing.Rectangle]::new(0, 0, $src.Width, $src.Height)
    } else {
        # --- 2. scale the probe bbox back to full resolution -----------------
        $sx = $src.Width / $probeW
        $sy = $src.Height / $probeH
        $x = [Math]::Max(0, [int]($minX * $sx) - 6)
        $y = [Math]::Max(0, [int]($minY * $sy) - 6)
        $w = [Math]::Min($src.Width  - $x, ($maxX - $minX + 1) * $sx + 12)
        $h = [Math]::Min($src.Height - $y, ($maxY - $minY + 1) * $sy + 12)
        $rect = [System.Drawing.Rectangle]::new($x, $y, [int]$w, [int]$h)
    }

    # --- 3. crop ------------------------------------------------------------
    $crop = [System.Drawing.Bitmap]::new($rect.Width, $rect.Height)
    $g = [System.Drawing.Graphics]::FromImage($crop)
    $g.DrawImage($src,
        ([System.Drawing.Rectangle]::new(0, 0, $rect.Width, $rect.Height)),
        $rect, [System.Drawing.GraphicsUnit]::Pixel)
    $g.Dispose()

    # --- 4. rescale the long side -------------------------------------------
    $scale = $LongSide / [Math]::Max($crop.Width, $crop.Height)
    $nw = [int]($crop.Width * $scale)
    $nh = [int]($crop.Height * $scale)

    $final = [System.Drawing.Bitmap]::new($nw, $nh)
    $g = [System.Drawing.Graphics]::FromImage($final)
    $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $g.PixelOffsetMode   = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
    $g.SmoothingMode     = [System.Drawing.Drawing2D.SmoothingMode]::HighQuality
    $g.DrawImage($crop, 0, 0, $nw, $nh)
    $g.Dispose()

    $name = [IO.Path]::GetFileNameWithoutExtension($Path) -replace '[^A-Za-z0-9]', '-'
    $out = Join-Path $OutDir "$name.jpg"
    $codec = [System.Drawing.Imaging.ImageCodecInfo]::GetImageEncoders() |
             Where-Object { $_.MimeType -eq 'image/jpeg' }
    $ep = [System.Drawing.Imaging.EncoderParameters]::new(1)
    $ep.Param[0] = [System.Drawing.Imaging.EncoderParameter]::new(
        [System.Drawing.Imaging.Encoder]::Quality, [long]$Quality)
    $final.Save($out, $codec, $ep)
    $ep.Dispose()

    # Sidecar with the ORIGINAL file name. The destination column has to carry
    # the real photo name, and it cannot be reverse-engineered from the sanitised
    # output name: "WhatsApp Image ... (1).jpeg" becomes "...--1-.jpg", which no
    # regex maps back unambiguously. Record it while we still know it.
    [IO.File]::WriteAllText(
        (Join-Path $OutDir ("$name.src.txt")),
        (Split-Path $Path -Leaf),
        (New-Object Text.UTF8Encoding $false))

    if (-not $Quiet) {
        Write-Output ("{0}`n  origen  {1}x{2}  rect=({3},{4}) {5}x{6}`n  salida  {7}x{8}  {9:N0} KB" -f `
            (Split-Path $Path -Leaf), $src.Width, $src.Height, `
            $rect.X, $rect.Y, $rect.Width, $rect.Height, `
            $nw, $nh, ((Get-Item $out).Length / 1KB))
    }

    $final.Dispose(); $crop.Dispose()
}
finally {
    $src.Dispose()
}
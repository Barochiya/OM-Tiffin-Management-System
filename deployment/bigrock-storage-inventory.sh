#!/usr/bin/env bash
set -euo pipefail

private=/home1/maapn1f6/omtiffin-private
public=/home1/maapn1f6/omtiffinservices.com
[[ $(id -un) == maapn1f6 ]]
[[ $(realpath -e -- "$private") == "$private" ]]
[[ $(realpath -e -- "$public") == "$public" ]]

inventory() {
    local label=$1 directory=$2 resolved
    if [[ ! -d "$directory" ]]; then
        printf '%s\tmissing\n' "$label"
        return
    fi
    resolved=$(realpath -e -- "$directory")
    [[ "$resolved" == "$directory" ]]
    find -P "$directory" -xdev -type f \( -iname '*.pdf' -printf '%s\tpdf\n' -o \
        \( -iname '*.png' -o -iname '*.jpg' -o -iname '*.jpeg' -o -iname '*.webp' -o -iname '*.gif' \) -printf '%s\timage\n' -o \
        -printf '%s\tother\n' \) |
        awk -F '\t' -v label="$label" '
            { files++; bytes += $1 }
            $2 == "pdf" { pdfs++; pdf_bytes += $1 }
            $2 == "image" { images++; image_bytes += $1 }
            END { printf "%s\t%d\t%.0f\t%d\t%.0f\t%d\t%.0f\n", label,files,bytes,pdfs,pdf_bytes,images,image_bytes }
        '
}

printf 'Area\tFiles\tBytes\tPDFs\tPDF bytes\tImages\tImage bytes\n'
inventory 'Private uploads' "$private/private/uploads"
inventory 'Site uploads' "$public/uploads"
inventory 'Backups' "$private/backups"
inventory 'Private releases' "$private/releases"
inventory 'Public releases' "$public/releases"
inventory 'Project logs' "$private/logs"
inventory 'Project temporary files' "$private/tmp"

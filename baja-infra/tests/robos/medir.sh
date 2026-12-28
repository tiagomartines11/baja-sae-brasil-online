#!/usr/bin/env bash
# Looks at the server while the robots run: robos.sh starts and stops it. It
# only reads, and stops by itself if robos.sh was killed. One block of lines
# about every three seconds, for robos/medidas.ts:
#
#     T <seconds>                   when
#     S cpu <numbers>               the whole server's processors (/proc/stat)
#     M MemTotal: <kB>              the whole server's memory
#     M MemAvailable: <kB>
#     D <container>|<cpu>|<memory>  each container; 100% is one processor
#
#     medir.sh <container> [<container> ...]
set -euo pipefail
WANTED="$(printf '%s\n' "$@")"
while kill -0 "$PPID" 2> /dev/null; do
    echo "T $(date +%s)"
    echo "S $(head -1 /proc/stat)"
    sed -nE 's/^(MemTotal|MemAvailable): +([0-9]+).*/M \1: \2/p' /proc/meminfo
    # Only those that exist now: the robots' own is made later, and docker stats refuses a name it does not know.
    mapfile -t now < <(docker ps --format '{{.Names}}' | grep -xF "$WANTED" || true)
    [[ ${#now[@]} -eq 0 ]] || docker stats --no-stream --format 'D {{.Name}}|{{.CPUPerc}}|{{.MemUsage}}' "${now[@]}" 2> /dev/null || true
    sleep 1
done

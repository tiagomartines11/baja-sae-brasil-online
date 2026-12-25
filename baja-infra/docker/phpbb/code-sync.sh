#!/bin/sh
# code-sync.sh: compares and updates the phpBB code in a forum's volume.
#
# It runs INSIDE a throwaway container of the new phpBB image, started by
# baja-infra/scripts/upgrade-phpbb.sh. You never run it by hand.
#
#   /var/www/html                 the new code, as the image brings it
#   /volume                       the forum's code volume (what is live)
#   /usr/local/share/baja/phpbb   lists made when the image was built:
#       version, previous-version   e.g. 3.3.20 and 3.3.15
#       new.sha256                  every file the image brings
#       previous.sha256             every file of the ORIGINAL previous phpBB
#
# Why the list of the previous version: a file that is in the volume and not
# in the new code is either an old core file (delete it) or something an
# admin added, such as a smiley or an extension (never delete it). Only the
# old version's own file list can tell the two apart.
#
# Commands:
#   plan         print what would change, one "<action><TAB><path>" per line
#   apply        do it; safe to repeat, it always starts from what is there
#   save         write a .tar.gz of the volume's code to standard output
#   restore      read that .tar.gz from standard input and put it back
#   clear-cache  empty cache/, except the queue of e-mails not sent yet
#   version      print the version of the code in the volume
#
# Actions in a plan:
#   add      the new version has it, the volume does not
#   change   both have it, with different content
#   delete   the new version dropped it
#   edited   (information) somebody changed this core file by hand; the
#            change is lost, but stays in the saved copy
#   keep     (information) not phpBB's and not ours: left alone
set -eu
# shellcheck disable=SC3040  # busybox ash, the only shell this runs in, has it
set -o pipefail

IMAGE=/var/www/html
VOLUME=/volume
DATA=/usr/local/share/baja/phpbb
BRANDING=/usr/local/share/baja/branding/site_logo.svg
TMP="$(mktemp -d)"
trap 'rm -rf -- "$TMP"' EXIT

# Directories that belong wholly to the image, when the image has them. The
# previous versions of these are not in previous.sha256 (which is phpBB
# alone), so whatever the image no longer has in there is deleted.
bundled_dirs() {
    for dir in ext/baja/auth ext/bakasura/xforwardedfor ext/vse/abbc3 \
               language/pt_br styles/prosilver/theme/pt_br; do
        if [ -d "${IMAGE}/${dir}" ]; then echo "$dir"; fi
    done
}

# Every code file in the volume, as "./path". What is pruned here is never
# read, copied, saved or deleted by any command below: the uploads, phpBB's
# store/, cache/, and config.php (which holds the database password).
volume_files() {
    ( cd "$VOLUME" && find . \
        \( -path ./files -o -path ./images/avatars/upload -o -path ./store -o -path ./cache \) -prune \
        -o \( -type f -o -type l \) ! -path ./config.php -print )
}

plan() {
    bundled_dirs > "${TMP}/bundled"
    volume_files > "${TMP}/volume.files"
    ( cd "$VOLUME" && tr '\n' '\0' < "${TMP}/volume.files" | xargs -0 -r sha256sum ) > "${TMP}/volume.sha256"
    logo=none
    if [ -f "$BRANDING" ]; then logo="$(sha256sum "$BRANDING" | cut -d' ' -f1)"; fi
    # Each list line is a 64-character hash, two spaces, "./" and the path.
    awk -v logo="$logo" '
        function ours(p,   d) {
            for (d in bundled) if (index(p, d "/") == 1) return 1
            return 0
        }
        function untouchable(p) {
            return p == "config.php" || p ~ /^(files|store|cache|images\/avatars\/upload)\//
        }
        FNR == 1 { list++ }
        list == 1 { bundled[$0] = 1; next }
        { hash = substr($0, 1, 64); path = substr($0, 69) }
        untouchable(path) { next }
        list == 2 { old[path] = hash; next }
        list == 3 { new[path] = hash; next }
        {
            seen[path] = 1
            if (path in new) {
                if (hash == new[path]) next
                # The entrypoint puts our logo over this file on every boot.
                if (path == "styles/prosilver/theme/images/site_logo.svg" && hash == logo) next
                print "change\t" path
                if ((path in old) && hash != old[path]) print "edited\t" path
            } else if (path in old) {
                print "delete\t" path
                if (hash != old[path]) print "edited\t" path
            } else if (ours(path)) {
                print "delete\t" path
            } else {
                print "keep\t" path
            }
        }
        END { for (path in new) if (!(path in seen)) print "add\t" path }
    ' "${TMP}/bundled" "${DATA}/previous.sha256" "${DATA}/new.sha256" "${TMP}/volume.sha256" | sort
}

# Makes the folders the files listed in $1 need, owned like the rest.
make_dirs() {
    sed -n 's#/[^/]*$##p' "$1" | sort -u | while IFS= read -r dir; do
        made=""
        while [ ! -d "${VOLUME}/${dir}" ]; do
            made="${dir}
${made}"
            case "$dir" in */*) dir="${dir%/*}" ;; *) break ;; esac
        done
        printf '%s' "$made" | while IFS= read -r one; do
            mkdir "${VOLUME}/${one}"
            chown www-data:www-data "${VOLUME}/${one}"
        done
    done
}

# Deletes the files listed in $1, and the folders that leaves empty.
delete_files() {
    ( cd "$VOLUME" && while IFS= read -r path; do
        rm -f -- "$path"
        case "$path" in */*) rmdir -p -- "${path%/*}" 2>/dev/null || true ;; esac
    done < "$1" )
}

apply() {
    plan > "${TMP}/plan"
    awk -F'\t' '$1 == "add" || $1 == "change" { print $2 }' "${TMP}/plan" > "${TMP}/copy"
    awk -F'\t' '$1 == "delete" { print $2 }' "${TMP}/plan" > "${TMP}/delete"
    if [ -s "${TMP}/copy" ]; then
        make_dirs "${TMP}/copy"
        tar -C "$IMAGE" -cf - -T "${TMP}/copy" | tar -C "$VOLUME" -xpf -
    fi
    delete_files "${TMP}/delete"
    sync
    # Compare again, from the files on disk: nothing may be left to do.
    if plan | grep -E '^(add|change|delete)' >&2; then
        echo "code-sync: the volume still differs from the image (above)" >&2
        exit 1
    fi
    echo "copied $(wc -l < "${TMP}/copy") files, deleted $(wc -l < "${TMP}/delete")"
}

save() {
    volume_files > "${TMP}/list"
    tar -C "$VOLUME" -czf - -T "${TMP}/list"
}

restore() {
    cat > "${TMP}/code.tar.gz"
    gzip -t "${TMP}/code.tar.gz"
    tar -tzf "${TMP}/code.tar.gz" | sed 's#^\./##' > "${TMP}/saved"
    grep -qx 'includes/constants.php' "${TMP}/saved" || { echo "code-sync: not a saved copy of a forum" >&2; exit 1; }
    # Delete only what the upgrade itself brought. An extension somebody
    # installed after the upgrade is in neither list, and stays.
    awk 'NR == FNR { saved[$0] = 1; next }
         { path = substr($0, 69) }
         path == "config.php" || path ~ /^(files|store|cache|images\/avatars\/upload)\// { next }
         !(path in saved) { print path }' "${TMP}/saved" "${DATA}/new.sha256" > "${TMP}/delete"
    delete_files "${TMP}/delete"
    make_dirs "${TMP}/saved"
    tar -C "$VOLUME" -xpzf "${TMP}/code.tar.gz"
    sync
    echo "restored $(wc -l < "${TMP}/saved") files, deleted $(wc -l < "${TMP}/delete")"
}

# phpBB keeps compiled classes and settings here; the old version's would
# break the new one's first command. cache/queue.php is different: it holds
# e-mails waiting for the cron sidecar, and exists nowhere else.
clear_cache() {
    find "${VOLUME}/cache" -mindepth 1 -maxdepth 1 \
        ! -name .htaccess ! -name 'index.htm*' ! -name 'queue.php*' -exec rm -rf -- {} +
}

case "${1:-}" in
    plan) plan ;;
    apply) apply ;;
    save) save ;;
    restore) restore ;;
    clear-cache) clear_cache ;;
    version) sed -n "s/^@\{0,1\}define('PHPBB_VERSION', *'\([^']*\)').*/\1/p" "${VOLUME}/includes/constants.php" ;;
    *) echo "usage: code-sync.sh plan|apply|save|restore|clear-cache|version" >&2; exit 2 ;;
esac

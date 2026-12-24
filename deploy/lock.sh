# Sourced by entrypoint.sh and reset.sh: one provisioning run at a time, in every container that
# mounts the uploads volume. An flock ends with the processes that hold the file open, so a killed
# run leaves nothing behind. The file stays: removing it would let two runs lock two files.
# shellcheck shell=bash
lock_file=/var/www/html/wp-content/uploads/.fixwell-provision.lock

# Held on descriptor 9 until the caller closes it or ends.
take_provision_lock() { # name of the caller
    local wait="${FIXWELL_LOCK_WAIT:-300}"
    exec 9>>"$lock_file"
    ! flock --nonblock 9 || return 0
    echo "$1: waiting for the provisioning lock $lock_file (another run is in progress)"
    if ! flock --wait "$wait" 9; then
        echo "$1: error: the provisioning lock $lock_file was still held after $wait s" >&2
        exit 1
    fi
    echo "$1: got the provisioning lock"
}

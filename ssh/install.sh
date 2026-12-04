#!/bin/sh
#
# install.sh - install the server side of SSH access to one's files (rsync, scp, sftp), as root,
# from this folder (files_sharding/ssh). Installs what is the same on every server: the scripts
# (root-owned: sshd refuses an AuthorizedKeysCommand in a directory others can write to - the app
# directory belongs to the web server), sd_transfer.conf, the sudo rule, the account 'data' and the
# log file. It does NOT change sshd_config or hosts.allow - see README.md, "SSH access".
# Needs: rsync, python3, rclone, sudo (rrsync: the system's, else the bundled ./rrsync). Re-running is harmless.
set -e
# Complete search path: at boot, PATH lacks /usr/local/sbin (visudo on FreeBSD).
PATH=/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin
cd "$(dirname "$0")"
case "$(uname -s)" in
	FreeBSD) conf=sd_transfer.conf.freebsd; sudoersd=/usr/local/etc/sudoers.d; group=wheel ;;
	Linux)   conf=sd_transfer.conf.linux;   sudoersd=/etc/sudoers.d;           group=root ;;
	*) echo "unsupported system"; exit 1 ;;
esac
. ./$conf
# rrsync: the system's own if it has one (Debian/Ubuntu), else the bundled copy, pointed at the local rsync
if [ ! -x "$RRSYNC" ]; then
	rsync_bin="$(command -v rsync)" || { echo "missing: rsync - see README.md"; exit 1; }
	sed "s|^RSYNC = .*|RSYNC = '$rsync_bin'|" rrsync > "$RRSYNC.tmp" && chmod 755 "$RRSYNC.tmp" && mv "$RRSYNC.tmp" "$RRSYNC"
	echo "installed the bundled rrsync as $RRSYNC (RSYNC = $rsync_bin)"
fi
for b in "$RRSYNC" "$RCLONE" "$(command -v sudo)" "$(command -v python3)"; do
	[ -x "$b" ] || { echo "missing: $b - see README.md, SSH access, Requirements"; exit 1; }
done
mkdir -p /usr/local/libexec /usr/local/etc "$sudoersd"
install -o root -g $group -m 755 sd_ssh_keys sd_transfer sd_transfer_www /usr/local/libexec/
[ -f /usr/local/etc/sd_transfer.conf ] || install -o root -g $group -m 644 $conf /usr/local/etc/sd_transfer.conf
install -o root -g $group -m 440 sudoers "$sudoersd/sd_transfer"
visudo -c -q
if ! id "$LOGIN_USER" >/dev/null 2>&1; then
	case "$(uname -s)" in
		FreeBSD) pw useradd "$LOGIN_USER" -c "SSH access to users' files" -d /var/empty -s /bin/sh -w no ;;
		Linux)   useradd -r -d /nonexistent -s /bin/sh -c "SSH access to users' files" "$LOGIN_USER"; usermod -p '*' "$LOGIN_USER" ;;
	esac
fi
touch "$LOG" && chown "$WWW_USER" "$LOG"
echo "Installed. Next: the 'Match User $LOGIN_USER' block (sshd_config.add) in sshd_config, hosts.allow, then"
echo "  sudo -u $WWW_USER php $OCC files_sharding:ssh-keys     # build the key index"

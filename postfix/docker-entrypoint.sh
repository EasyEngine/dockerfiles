#!/bin/sh

# /etc/postfix is a per-site volume, so sites created on older images get stdout logging here, not from the image's main.cf.
if [ "$1" = postfix ]; then
	if [ -z "$(postconf -h maillog_file)" ]; then
		postconf -e maillog_file=/dev/stdout || echo "warning: could not set maillog_file" >&2
	fi
	# Postfix older than 3.4 wrote master.cf without the postlogd service that maillog_file needs.
	if [ -z "$(postconf -M postlog/unix-dgram 2>/dev/null)" ]; then
		postconf -Me 'postlog/unix-dgram = postlog unix-dgram n - n - 1 postlogd' || echo "warning: could not add the postlog service" >&2
	fi
fi

exec "$@"

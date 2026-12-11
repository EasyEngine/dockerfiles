#!/bin/bash
set -euo pipefail -o nounset

nr_ini=/usr/local/etc/php/conf.d/newrelic.ini
# Marks a license the entrypoint wrote, so clearing the key resets it and a license set by hand stays.
nr_from_env='; from NEWRELIC_LICENSE_KEY'
warn() { echo "docker-entrypoint: $*" >&2 || true; }
# The values land in a double-quoted ini string (where PHP expands ${...}) and a sed replacement.
nr_value_ok() { [[ $1 != *[\"\\\$]* && $1 != *[[:cntrl:]]* ]]; }
nr_sed_escape() { printf '%s' "$1" | sed 's/[\\|&]/\\&/g'; }
# nr_set <key regex> <line>: replace the key's lines (PHP allows leading blanks), or append one when the ini has none.
nr_set() {
    local last
    last=$(grep -a "^[[:space:]]*$1[[:space:]]*=" "$nr_ini" | tail -n 1)
    if [[ -n "$last" ]]; then
        # PHP uses the last assignment, so only that one decides whether to write.
        [[ "$last" == "$2" ]] && return
        sed -i --follow-symlinks "s|^[[:space:]]*$1[[:space:]]*=.*|$(nr_sed_escape "$2")|" "$nr_ini"
    else
        if [[ -s "$nr_ini" && -n "$(tail -c 1 "$nr_ini")" ]]; then
            printf '\n' >> "$nr_ini" || return
        fi
        printf '%s\n' "$2" >> "$nr_ini"
    fi
}
# The app name is set only over the image's placeholder or when missing, so a name set by hand stays.
nr_set_appname() {
    local last placeholder="^[[:space:]]*newrelic\\.appname[[:space:]]*=[[:space:]]*(\"PHP Application\"|'PHP Application'|PHP Application)[[:space:]]*(;.*)?\$"
    last=$(grep -a "^[[:space:]]*newrelic\.appname[[:space:]]*=" "$nr_ini" | tail -n 1)
    [[ -z "$last" || "$last" =~ $placeholder ]] || return 0
    nr_set 'newrelic\.appname' "newrelic.appname = \"$NEWRELIC_APPNAME\""
}
# The 8.1 image's ini turns off tracing, span events and log forwarding (newrelic-php-agent#577), and a php-fpm zip's ini doesn't:
# add each of those keys the site's ini lacks, so a value set by hand stays. The other images' ini sets none of them.
nr_add_image_defaults() {
    local key line
    for key in cross_application_tracer.enabled distributed_tracing_enabled span_events_enabled \
        application_logging.enabled application_logging.forwarding.enabled application_logging.metrics.enabled; do
        key="newrelic\\.${key//./\\.}"
        line=$(grep -a "^[[:space:]]*$key[[:space:]]*=" /data/newrelic.ini | tail -n 1)
        [[ -z "$line" ]] || grep -aq "^[[:space:]]*$key[[:space:]]*=" "$nr_ini" || nr_set "$key" "$line" || return
    done
}

# Back to the image's placeholder, which is how a site that never had a key runs.
nr_clear_license() {
    local last placeholder
    last=$(grep -a "^[[:space:]]*newrelic\.license[[:space:]]*=" "$nr_ini" | tail -n 1)
    # An editor's trailing CR or blanks still leave the line marked.
    last=${last%"${last##*[![:space:]]}"}
    [[ "$last" == *"$nr_from_env" ]] || return 0
    placeholder=$(grep -a "^[[:space:]]*newrelic\.license[[:space:]]*=" /data/newrelic.ini 2>/dev/null | tail -n 1)
    if [[ -z "$placeholder" ]]; then
        warn "/data/newrelic.ini has no newrelic.license line, the license in $nr_ini left as is"
        return 0
    fi
    nr_set 'newrelic\.license' "$placeholder"
}

if [[ -z "${NEWRELIC_LICENSE_KEY:-}" ]] || [[ -z "${NEWRELIC_APPNAME:-}" ]]; then
    if [[ -f "$nr_ini" ]] && ! nr_clear_license; then
        warn "could not reset the New Relic license in $nr_ini"
    fi
elif ! nr_value_ok "$NEWRELIC_LICENSE_KEY" || ! nr_value_ok "$NEWRELIC_APPNAME"; then
    warn "NEWRELIC_LICENSE_KEY or NEWRELIC_APPNAME has a quote, backslash, \$ or control character, $nr_ini left as is"
else
    if [[ -L "$nr_ini" && ! -e "$nr_ini" ]]; then
        warn "$nr_ini is a dangling symlink, left as is"
    # A site config made from a php-fpm zip (ee site update --php) has no newrelic.ini: start from the image's copy instead of failing.
    elif [[ ! -e "$nr_ini" ]] && ! cp /data/newrelic.ini "$nr_ini"; then
        warn "could not create $nr_ini, New Relic stays off"
    fi
    # The license is set by key, not by placeholder, so a changed key reaches an ini written on an earlier start.
    if [[ -f "$nr_ini" ]] && ! { nr_set 'newrelic\.license' "newrelic.license = \"$NEWRELIC_LICENSE_KEY\" $nr_from_env" && nr_set_appname && nr_add_image_defaults; }; then
        warn "could not write the New Relic settings to $nr_ini"
    fi
fi

exec "$@"

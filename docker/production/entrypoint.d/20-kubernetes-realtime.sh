#!/bin/sh
# On Kubernetes, the realtime and terminal servers run in their own pod.
if [ -n "${REALTIME_HOST:-}" ]; then
    case "$REALTIME_HOST" in
        *[!a-zA-Z0-9.-]*)
            echo "REALTIME_HOST is not a host name." >&2
            exit 1
            ;;
    esac
    file=${NGINX_SITE_FILE:-/etc/nginx/site-opts.d/http.conf}
    sed -i -e "s|http://127\.0\.0\.1:6001|http://$REALTIME_HOST:6001|" -e "s|http://127\.0\.0\.1:6002|http://$REALTIME_HOST:6002|" "$file"
fi

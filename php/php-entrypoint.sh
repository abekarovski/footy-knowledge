#!/bin/sh
set -e

# Xdebug toggle. The extension exists only in images built with INSTALL_XDEBUG=true
# (docker-compose.local.yml). XDEBUG_START_WITH_REQUEST (trigger|yes|no|default) overrides php/xdebug.ini.
XDEBUG_START="${XDEBUG_START_WITH_REQUEST:-trigger}"
case "$XDEBUG_START" in
    trigger|yes|no|default) ;;
    *) echo "Invalid XDEBUG_START_WITH_REQUEST '$XDEBUG_START' (trigger|yes|no|default). Using trigger."; XDEBUG_START=trigger ;;
esac

if [ "$XDEBUG_ENABLED" = "true" ]; then
    if [ -f "$(php-config --extension-dir)/xdebug.so" ]; then
        printf 'zend_extension=xdebug\nxdebug.start_with_request=%s\n' "$XDEBUG_START" > /usr/local/etc/php/conf.d/zz-xdebug.ini
        echo "Xdebug enabled (start_with_request=$XDEBUG_START)."
    else
        echo "XDEBUG_ENABLED=true but this image was built without Xdebug (INSTALL_XDEBUG). Ignoring."
    fi
else
    : > /usr/local/etc/php/conf.d/zz-xdebug.ini
fi

exec "$@"

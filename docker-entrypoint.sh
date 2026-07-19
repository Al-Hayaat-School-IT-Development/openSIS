#!/bin/sh
set -e

# Regenerate Data.php from environment on every boot so the container is
# stateless. The install wizard writes its own Data.php with the same values
# (the wizard's copy lives on the ephemeral FS and is lost on restart — this
# recreates it). OPENSIS_DB_* must match what was entered in the wizard.
if [ -n "$OPENSIS_DB_HOST" ]; then
  cat > /var/www/html/Data.php <<EOF
<?php
\$DatabaseType = 'mysqli';
\$DatabaseServer = '${OPENSIS_DB_HOST}';
\$DatabaseUsername = '${OPENSIS_DB_USER}';
\$DatabasePassword = '${OPENSIS_DB_PASSWORD}';
\$DatabaseName = '${OPENSIS_DB_NAME}';
\$DatabasePort = '${OPENSIS_DB_PORT:-3306}';
?>
EOF
  chown www-data:www-data /var/www/html/Data.php
fi

exec "$@"

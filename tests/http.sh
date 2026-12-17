#!/bin/sh
set -eu

address=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false);')
php -S "$address" tests/response.php &
server=$!
trap 'kill "$server"' EXIT

sleep 0.1
response=$(curl --noproxy '*' --http1.1 --silent --show-error --max-time 5 --retry 3 --retry-connrefused \
    --write-out '|%{http_code}' "http://$address/")
if [ "$response" != 'hello|201' ]; then
    echo "Unexpected HTTP response: $response" >&2
    exit 1
fi

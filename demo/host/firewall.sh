#!/bin/sh
# Egress rules for the snappdf user: replies to accepted connections and loopback port $2
# (the service's own /_doc endpoint) only. Everything else, including other local services, is rejected.
set -eu
U=snappdf
case "${1:-}" in
up)
    port="$2"
    for ipt in iptables ip6tables; do
        $ipt -N SNAPPDF 2>/dev/null || $ipt -F SNAPPDF
        $ipt -A SNAPPDF -m conntrack --ctstate ESTABLISHED,RELATED -j ACCEPT
        [ "$ipt" = iptables ] && $ipt -A SNAPPDF -o lo -d 127.0.0.1 -p tcp --dport "$port" -j ACCEPT
        $ipt -A SNAPPDF -j REJECT
        $ipt -C OUTPUT -m owner --uid-owner "$U" -j SNAPPDF 2>/dev/null || $ipt -I OUTPUT 1 -m owner --uid-owner "$U" -j SNAPPDF
    done
    ;;
down)
    for ipt in iptables ip6tables; do
        $ipt -D OUTPUT -m owner --uid-owner "$U" -j SNAPPDF 2>/dev/null || true
        $ipt -F SNAPPDF 2>/dev/null || true
        $ipt -X SNAPPDF 2>/dev/null || true
    done
    ;;
*)
    echo "usage: $0 up <port> | down" >&2
    exit 2
    ;;
esac

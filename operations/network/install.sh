set -euo pipefail
cd /usr/local/share/reklam-network/v1
exec 9>/run/lock/reklam-network.lock
flock -n 9
base=/etc/nginx/conf.d
save=$(mktemp -d)
rollback(){
 while read -r host dir;do
  target="$base/users/$dir/reklam-network.conf"
  if [ -f "$save/$host" ];then cp "$save/$host" "$target";elif [ -f "$save/$host.new" ];then rm -f "$target";fi
 done <hosts
 if [ -f "$save/old-map" ];then cp "$save/old-map" "$base/00-reklam-network.conf";fi
 if [ -f "$save/new-map" ];then rm -f "$base/00-reklam-network.conf";fi
}
trap rollback ERR
map="$base/00-reklam-network.conf"
if [ -f "$map" ];then cp "$map" "$save/old-map";else touch "$save/new-map";fi
install -m644 00-reklam-network.conf "$map.tmp"
mv "$map.tmp" "$map"
while read -r host dir;do
 if [ "$1" != stage ] && [[ " $* " != *" $host "* ]];then continue;fi
 target="$base/users/$dir/reklam-network.conf"
 if [ -f "$target" ];then cp "$target" "$save/$host";else touch "$save/$host.new";fi
 ext=conf
 if [ "$1" = on ];then ext=on;fi
 install -m644 "$host.$ext" "$target"
done <hosts
nginx -t && systemctl reload nginx || { rollback;exit 1; }
trap - ERR
rm -rf "$save"

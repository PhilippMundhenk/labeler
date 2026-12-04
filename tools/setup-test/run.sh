#!/bin/sh
# The setup assistant against a real SSH server (Dockerfile in this folder): the interface on
# this machine sets up the "Pi" through its API, the way the dialog does, then checks again.
#   sh tools/setup-test/run.sh
set -eu
cd "$(dirname "$0")/../.."
data=$(mktemp -d)
jar=$data/cookies
api() { curl -fsS -b "$jar" -c "$jar" "http://127.0.0.1:8090/api.php?action=$1${2:-}"; }
post() { action=$1; shift; curl -sS -b "$jar" -c "$jar" -H 'Content-Type: application/json' -d "$1" "http://127.0.0.1:8090/api.php?action=$action"; }
field() { php -r '$d = json_decode(stream_get_contents(STDIN), true); echo is_scalar($d[$argv[1]] ?? null) ? $d[$argv[1]] : json_encode($d[$argv[1]] ?? null);' "$1"; }

docker build -q -t labeler-pi tools/setup-test >/dev/null
docker rm -f labeler-pi >/dev/null 2>&1 || true
docker run -d --name labeler-pi --privileged --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw -p 2222:22 -p 8631:8631 labeler-pi >/dev/null
trap 'docker logs labeler-pi 2>&1 | tail -20; docker rm -f labeler-pi >/dev/null 2>&1; kill $ui 2>/dev/null || true' EXIT
for i in $(seq 1 60); do ssh-keyscan -p 2222 127.0.0.1 >/dev/null 2>&1 && break; sleep 1; done

LABELER_DATA_DIR=$data/ui LABELER_PASSWORD=secret-password PHP_CLI_SERVER_WORKERS=4 \
  php -S 127.0.0.1:8090 -t public >"$data/ui.log" 2>&1 &
ui=$!
for i in $(seq 1 30); do curl -fsS http://127.0.0.1:8090/api.php?action=health >/dev/null 2>&1 && break; sleep 0.3; done
post login '{"password":"secret-password"}' | grep -q '"ok":true'

pi='"host":"127.0.0.1","port":2222,"user":"pi"'
fingerprint=$(post setup-scan "{$pi}" | field fingerprint)
echo "fingerprint $fingerprint"
post setup-probe "{$pi,\"password\":\"raspberry\",\"fingerprint\":\"$fingerprint\"}" > "$data/probe.json"
grep -q '"id":"install"' "$data/probe.json" || { cat "$data/probe.json"; echo "FAIL: no install planned"; exit 1; }
grep -q '"sudo":false' "$data/probe.json"

job=$(post setup-apply "{$pi,\"drivers\":[\"ql\"],\"sudo_password\":\"raspberry\"}" | field job)
echo "job $job"
for i in $(seq 1 300); do
  api setup-job "&job=$job" > "$data/job.json"
  state=$(field state < "$data/job.json")
  [ "$state" = done ] || [ "$state" = failed ] && break
  sleep 2
done
php -r '$j = json_decode(file_get_contents($argv[1]), true); echo implode("\n", $j["log"]), "\n", json_encode($j["result"]), "\n";' "$data/job.json"
[ "$state" = done ] || { docker exec labeler-pi systemctl status labeler-agent --no-pager -l | tail -15; echo "FAIL: the job ended $state"; exit 1; }

status=$(api status '&printer=127-0-0-1-2222-ql')
echo "$status" | grep -q '"driver":"ql"' || { echo "$status"; echo "FAIL: the agent's QL printer is not there"; exit 1; }
echo "$status" | grep -q 'No Brother QL printer found'
echo "$status" | grep -q '"reachable":true'
again=$(post setup-probe "{$pi}")
echo "$again" | grep -q '"ok":true' || { echo "$again"; echo "FAIL: checking again finds something to do"; exit 1; }
docker exec labeler-pi systemctl is-active labeler-agent
echo "setup assistant test passed"

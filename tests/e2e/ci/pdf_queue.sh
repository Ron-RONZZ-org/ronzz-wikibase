#!/bin/bash
# PDF extraction queue E2E (save hook -> excluded type -> dedicated worker).
# CI suite script: env (API_URL, MW_ADMIN_NAME, MW_ADMIN_PASS, COMPOSE,
# GITHUB_RUN_ID) comes from the workflow.
set -euo pipefail
db() {
  $COMPOSE exec -T wikibase php maintenance/run.php sql.php --json --query "$1" 2>/dev/null
}
num() {
  python3 -c 'import sys,json; print(json.load(sys.stdin)[0]["n"])'
}
# The type must be registered and excluded from the default queue;
# otherwise a generic runner would consume a minutes-long OCR job.
cfg=$($COMPOSE exec -T wikibase php maintenance/run.php eval.php <<< '$c = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig(); $e = $c->get( "JobTypesExcludedFromDefaultQueue" ); $f = $c->get( "JobTypeConf" )["extractPdfText"] ?? null; $k = $c->get( "JobClasses" )["extractPdfText"] ?? null; echo ( in_array( "extractPdfText", $e, true ) ? "excluded" : "NOT-EXCLUDED" ) . " " . ( $f !== null ? "typeconf" : "NO-TYPECONF" ) . " " . ( $k !== null ? "class" : "NO-CLASS" ) . "\n";')
echo "queue config: $cfg"
echo "$cfg" | grep -q '^excluded typeconf class$'
# No generic runner may consume the test job while we inspect it.
$COMPOSE stop wikibase-jobrunner > /dev/null
# A clean slate: the page-flow E2E also uploads PDFs, but its jobs may
# point at pages it has already deleted.
db "DELETE FROM job WHERE job_cmd='extractPdfText';" > /dev/null
# Upload a PDF as the admin. The UploadComplete hook must enqueue
# one job; nothing may consume it (the type is excluded from the
# default queue, and request-time jobs use that same default queue).
login_token=$(curl -s -c /tmp/pdfq.cookies -b /tmp/pdfq.cookies \
  "$API_URL?action=query&meta=tokens&type=login&format=json" \
  | python3 -c 'import sys,json; print(json.load(sys.stdin)["query"]["tokens"]["logintoken"])')
curl -s -c /tmp/pdfq.cookies -b /tmp/pdfq.cookies "$API_URL" \
  --data-urlencode action=login --data-urlencode "lgname=$MW_ADMIN_NAME" \
  --data-urlencode "lgpassword=$MW_ADMIN_PASS" \
  --data-urlencode "lgtoken=$login_token" --data-urlencode format=json > /tmp/queue-login.json
python3 -c 'import json; d=json.load(open("/tmp/queue-login.json")); assert d["login"]["result"] == "Success", d'
csrf=$(curl -s -b /tmp/pdfq.cookies "$API_URL?action=query&meta=tokens&format=json" \
  | python3 -c 'import sys,json; print(json.load(sys.stdin)["query"]["tokens"]["csrftoken"])')
echo 'JVBERi0xLjQKMSAwIG9iago8PCAvVHlwZSAvQ2F0YWxvZyAvUGFnZXMgMiAwIFIgPj4KZW5kb2JqCjIgMCBvYmoKPDwgL1R5cGUgL1BhZ2VzIC9LaWRzIFszIDAgUl0gL0NvdW50IDEgPj4KZW5kb2JqCjMgMCBvYmoKPDwgL1R5cGUgL1BhZ2UgL1BhcmVudCAyIDAgUiAvTWVkaWFCb3ggWzAgMCAzMDAgMzAwXSAvQ29udGVudHMgNCAwIFIgL1Jlc291cmNlcyA8PCAvRm9udCA8PCAvRjEgNSAwIFIgPj4gPj4gPj4KZW5kb2JqCjQgMCBvYmoKPDwgL0xlbmd0aCA0NCA+PgpzdHJlYW0KQlQgL0YxIDEyIFRmIDcyIDI2MCBUZCAoRTJFKSBUaiBFVAplbmRzdHJlYW0KZW5kb2JqCjUgMCBvYmoKPDwgL1R5cGUgL0ZvbnQgL1N1YnR5cGUgL1R5cGUxIC9CYXNlRm9udCAvSGVsdmV0aWNhID4+CmVuZG9iagp0cmFpbGVyCjw8IC9Sb290IDEgMCBSIC9TaXplIDYgPj4KJSVFT0YK' \
  | base64 -d > /tmp/queue.pdf
curl -s -b /tmp/pdfq.cookies -F action=upload -F format=json -F "token=$csrf" \
  -F "ignorewarnings=1" \
  -F "file=@/tmp/queue.pdf;type=application/pdf" \
  -F "filename=Queue-E2E-${GITHUB_RUN_ID:-local}.pdf" \
  -F "comment=PDF extraction queue E2E" "$API_URL" > /tmp/queue-upload.json
python3 -c 'import json; d=json.load(open("/tmp/queue-upload.json")); assert d.get("upload",{}).get("result") == "Success", d'
for i in $(seq 1 10); do
  if [ "$(db "SELECT COUNT(*) AS n FROM job WHERE job_cmd='extractPdfText';" | num)" -ge 1 ]; then
    break
  fi
  sleep 1
done
queued=$(db "SELECT COUNT(*) AS n FROM job WHERE job_cmd='extractPdfText';" | num)
echo "extractPdfText jobs: $queued"
if [ "$queued" -eq 0 ]; then
  echo "--- upload response ---"
  cat /tmp/queue-upload.json
  echo "--- File pages matching the upload ---"
  db "SELECT page_title FROM page WHERE page_namespace = 6 AND page_title LIKE 'Queue-E2E-%';"
  echo "--- job table by type ---"
  db "SELECT job_cmd, COUNT(*) AS n FROM job GROUP BY job_cmd;"
fi
test "$queued" -ge 1
attempts=$(db "SELECT COUNT(*) AS n FROM job WHERE job_cmd='extractPdfText' AND job_attempts > 0;" | num)
test "$attempts" -eq 0
# The AddSource/UpdateSource access-file path (action=accessupload)
# must enqueue too — the old source-form skip is gone.
access_label="QueueAccessE2E-${GITHUB_RUN_ID:-local}"
curl -s -b /tmp/pdfq.cookies -F action=accessupload -F format=json -F "token=$csrf" \
  -F mode=file -F "label=$access_label" -F internal=0 \
  -F "file=@/tmp/queue.pdf;type=application/pdf" \
  "$API_URL" > /tmp/queue-accessupload.json
python3 -c 'import json; d=json.load(open("/tmp/queue-accessupload.json")); assert d.get("accessupload",{}).get("fileTitle"), d'
access_queued=0
for i in $(seq 1 10); do
  access_queued=$(db "SELECT COUNT(*) AS n FROM job WHERE job_cmd='extractPdfText' AND job_title='${access_label}.pdf';" | num)
  if [ "$access_queued" -ge 1 ]; then
    break
  fi
  sleep 1
done
echo "accessupload extractPdfText jobs: $access_queued"
test "$access_queued" -ge 1
# Drain one job explicitly: no Tika in CI, so the extraction fails and
# the job is released for retry (attempts=1), not acked.
out=$($COMPOSE exec -T wikibase php maintenance/run.php runJobs.php \
  --type=extractPdfText --maxjobs=1 --result=json)
echo "$out"
echo "$out" | python3 -c 'import sys,json; d=json.load(sys.stdin); assert d["jobs"], "no job was popped"; j=d["jobs"][0]; assert j["type"]=="extractPdfText", j; assert j["status"]=="failed", j'
db "SELECT COUNT(*) AS n FROM job WHERE job_cmd='extractPdfText' AND job_attempts = 1;" \
  | python3 -c 'import sys,json; assert int(json.load(sys.stdin)[0]["n"]) >= 1'
$COMPOSE start wikibase-jobrunner > /dev/null


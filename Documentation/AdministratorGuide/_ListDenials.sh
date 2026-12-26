REV=$(vendor/bin/typo3 http-guard:config-check | jq -r .policyRevision)
sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_*.log \
    | jq -r --arg rev "$REV" '
        select(.policyRevision == $rev and .decision != "allow")
        | [.decision, .reasonCode, (.host // "-"), (.port // "-"),
           ([.backtrace[]? | select(.file) | select(.file
               | test("/(netresearch/nr-http-guard|nr_http_guard|guzzlehttp|(cms-core|core)/Classes/(Http|Log|Utility)|cache/code/di)/") | not)
             | "\(.file):\(.line)"] | first // "-")] | @tsv' \
    | sort | uniq -c | sort -rn

# The deploy_id of this repository's newest deployment, only if it was queued
# before this job ($since) and failed. Prints nothing while one is new or running.
[.data[]? | select(.repository_root == $root)]
| max_by(.timestamps.queued | tonumber)
| select(. != null and (.timestamps.queued | tonumber) < $since and .timestamps.failed != null)
| .deploy_id

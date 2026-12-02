#!/bin/bash
# Fails unless the newest suite run of a commit, from the repository itself, succeeded.
# A pull request run does not count: it tests a merge commit, and its author may control the workflow.
# Usage: scripts/check-suite-run.sh REPOSITORY COMMIT
set -euo pipefail

repository=$1
commit=$2
conclusion="$(gh api "repos/$repository/actions/workflows/fork-suite.yaml/runs?head_sha=$commit&per_page=100" --jq "
	[.workflow_runs[]
		| select(.head_sha == \"$commit\" and .head_repository.full_name == \"$repository\")
		| select(.event == \"push\" or .event == \"workflow_dispatch\")
	][0] | .conclusion // .status // \"missing\"")"
if [ "$conclusion" != success ]; then
	echo "::error::The suite run of $commit is: $conclusion. Run the Fork suite workflow on this commit first."
	exit 1
fi
echo "The suite passed on $commit"

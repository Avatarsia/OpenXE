#!/usr/bin/env python3
"""Validate the production manifest and declared branch dependencies."""

import argparse
import json
from pathlib import Path
import re
import subprocess
import sys
import uuid


ORIGIN = "refs/remotes/origin/"


def git_succeeds(*args):
    return subprocess.run(
        ["git", *args], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    ).returncode == 0


def valid_branch(branch):
    return (
        isinstance(branch, str)
        and not branch.startswith("-")
        and git_succeeds("check-ref-format", "refs/heads/" + branch)
    )


def check_links(kind, links, refs, source_prefix):
    positions = {name: index for index, name in enumerate(refs)}
    for child, parents in links.items():
        if not valid_branch(child) or not isinstance(parents, list) or not all(valid_branch(p) for p in parents):
            raise ValueError("Dependencies must map valid branch names to lists of branch names")
        if child not in refs:
            if kind == "contains":
                raise ValueError("Missing topic for embedded inputs: " + child)
            continue
        for parent in parents:
            if kind == "contains":
                source = source_prefix + parent
            else:
                if parent not in refs:
                    raise ValueError(child + " requires active branch " + parent)
                if positions[parent] >= positions[child]:
                    raise ValueError(parent + " must precede " + child)
                source = refs[parent]
            if kind != "after" and not git_succeeds("merge-base", "--is-ancestor", source, refs[child]):
                raise ValueError(parent + " is not an ancestor of " + child)


def check_retained(retained, refs, source_prefix, split):
    """Only retire named sources whose reviewed commits remain in all owning topics."""
    missing = set()
    for source, owners in retained.items():
        if not valid_branch(source) or source in refs or not isinstance(owners, dict) or not owners:
            raise ValueError("Invalid retained source: " + source)
        ref = source_prefix + source
        status = subprocess.run(["git", "show-ref", "--verify", "--quiet", ref]).returncode
        if status == 1:
            missing.add(source)
        elif status != 0:
            raise ValueError("Cannot check source: " + source)
        for owner, commit in owners.items():
            if owner not in refs or not isinstance(commit, str) or not re.fullmatch("[0-9a-f]{40}", commit):
                raise ValueError("Invalid retained commit or topic for " + source + ": " + owner)
            if not git_succeeds("merge-base", "--is-ancestor", commit, refs[owner]):
                raise ValueError(source + " commit " + commit + " is not an ancestor of " + owner)
            # A live source may have advanced since review. Split tips are checked separately.
            if source not in missing and source not in split:
                if not git_succeeds("merge-base", "--is-ancestor", ref, refs[owner]):
                    raise ValueError(source + " is not an ancestor of " + owner)
    return missing


def validate(manifest, dependencies, local=False, rebased=False):
    branches = []
    for line in manifest.read_text(encoding="utf-8").splitlines():
        branch = line.strip()
        if not branch or branch.startswith("#"):
            continue
        if not valid_branch(branch):
            raise ValueError("Invalid branch name: " + branch)
        if branch in branches:
            raise ValueError("Duplicate branch: " + branch)
        branches.append(branch)
    if not branches:
        raise ValueError("Manifest contains no branches")

    rules = json.loads(dependencies.read_text(encoding="utf-8"))
    if not isinstance(rules, dict):
        raise ValueError("Dependency configuration must be an object")
    if "requires" not in rules:
        raise ValueError("requires must be an object")
    for key in ("requires", "after", "contains", "split", "retained"):
        if not isinstance(rules.get(key, {}), dict):
            raise ValueError(key + " must be an object")
    first, last = rules.get("first"), rules.get("last")
    if not valid_branch(first) or not valid_branch(last):
        raise ValueError("first and last must be valid branch names")
    if branches[0] != first:
        raise ValueError(first + " must be first in the manifest")
    if branches[-1] != last:
        raise ValueError(last + " must be last in the manifest")

    local = local or rebased
    prefix = "refs/heads/" if local else ORIGIN
    source_prefix = prefix if rebased else ORIGIN
    refs = {branch: prefix + branch for branch in branches}
    if local:
        if not git_succeeds("merge-base", "--is-ancestor", source_prefix + first, "HEAD"):
            raise ValueError("Local HEAD must include the control branch " + source_prefix + first)
        refs[first] = "HEAD"
    for branch, ref in refs.items():
        if not git_succeeds("rev-parse", "--verify", ref + "^{commit}"):
            if local:
                raise ValueError("Missing local branch: " + branch)
            raise ValueError("Missing remote branch: origin/" + branch)

    for kind in ("requires", "after", "contains"):
        check_links(kind, rules.get(kind, {}), refs, source_prefix)
    split = rules.get("split", {})
    missing = check_retained(rules.get("retained", {}), refs, source_prefix, split)
    for source, expected in split.items():
        if not valid_branch(source) or not isinstance(expected, str) or not re.fullmatch("[0-9a-f]{40}", expected):
            raise ValueError("Split sources must map branch names to commit IDs")
        if source in missing:
            continue
        tip = subprocess.run(
            ["git", "rev-parse", "--verify", source_prefix + source + "^{commit}"],
            capture_output=True, text=True,
        )
        if tip.returncode or tip.stdout.strip() != expected:
            raise ValueError("Review split source: " + source)
    return branches


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--manifest", type=Path, default=Path(".github/integration-branches.txt"))
    parser.add_argument("--dependencies", type=Path, default=Path(".github/integration-dependencies.json"))
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--github-output", type=Path)
    mode.add_argument("--local", action="store_true", help="Check HEAD and local integration branches")
    mode.add_argument("--local-rebase", action="store_true", help="Use local branches for all sources after a rebase")
    args = parser.parse_args()
    try:
        branches = validate(args.manifest, args.dependencies, args.local, args.local_rebase)
        if args.github_output:
            delimiter = "branches_" + uuid.uuid4().hex
            with args.github_output.open("a", encoding="utf-8", newline="\n") as output:
                output.write("branches<<" + delimiter + "\n" + "\n".join(branches) + "\n" + delimiter + "\n")
        print("Validated " + str(len(branches)) + " integration branches and their dependencies")
        return 0
    except (OSError, ValueError) as error:
        print("::error::" + str(error), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())

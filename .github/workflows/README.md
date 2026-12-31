# Production Build Workflow

Manually started GitHub Actions workflow that rebuilds the `production` branch
from the current `upstream/1.14.beta` plus all active feature branches
listed in `.github/integration-branches.txt` on `feature/ci-workflow`.

The production build is based on the openxe-org/openxe branch `1.14.beta`
(configured once as `UPSTREAM_BASE` in `build-production.yml`) and
requires PHP 8.3+.

## When it runs

- **On demand** via *Actions tab -> Build Production -> Run workflow*
- No scheduled runs or automatic runs on pushes/pull requests.

## What it does

After configuration validation, the workflow runs three passes, **all passes are attempted even on failure**,
so a single failing run reports *all* issues instead of stopping at the first
one. This lets you fix multiple conflicts in one go.

### Configuration validation

After fetching both remotes, configuration is loaded directly from the fetched
`origin/feature/ci-workflow` commit. The manifest already on `production` is not
used, so a manifest change takes effect in the next manually requested build.

`.github/integration-dependencies.json` declares the first and last branches
and five kinds of checks for the listed topics. The DHL billing branch follows
and includes both DHL REST tracking and Lexware Office.

- `requires` checks both manifest order and Git ancestry.
- `after` checks order only. The API calls WooCommerce services at runtime
  and does not inherit the importer history.
- `contains` requires each named source branch to exist and its current tip
  to be an ancestor of the topic. Use this for embedded inputs with open PRs.
- `split` pins the reviewed source tips for changes shared between topics.
  A moved tip always fails. Missing sources fail unless listed in `retained`.
- `retained` maps each source eligible for retirement to one or more topics
  and the full commit ID each topic must contain, even after branch deletion.
  For a whole source, record its tip. While it exists, its current tip must
  also be included. For a split source, record the integrated commit in each
  affected topic and keep the original tip in `split` for comparison.

Before retiring a source, verify the latest tip, check for PRs and unpushed
work, and archive any history outside the surviving topics. After a rebase,
compare the resulting files before updating the recorded IDs. Ancestry alone
cannot detect a later revert or prove equivalent behavior.

The 1.14.beta build uses beta114/feature/network-printer-module to keep
its 1.13 pull request on the original branch. The beta-specific remote override is
kept on beta114/config/production-remote-override to avoid combining two
versions of the upstream update targets. The other existing topics
retain their 1.13 tips as merge parents after replaying them on 1.14.beta.
Source branches for existing PRs and their split pins remain on 1.13.

Keep open PRs on their original branches. Incorporate a change once, then
merge its source into the owning topic. For split sources, record the
source and revision in the derived commit. PHP/PDF owns FPDI, WooCommerce
owns importer acknowledgements and shop assignment services, and the API
owns endpoints and RAML. Stationery owns logo upload and layout, including
the upload hint formerly changed by the dark theme.

### Pass 1 - isolated merge tests

Each integration branch is merged against `upstream/1.14.beta` alone on a
throwaway branch. This detects conflicts between the branch and the upstream
base (i.e. upstream has moved in a way that no longer matches the branch).

### Pass 2 - full integration build

All integration branches are merged in manifest
order onto a throwaway `production-candidate` branch. This detects
cross-feature conflicts (e.g. branch A and branch B both edit the same file
in incompatible ways, but each is fine against upstream).

### Pass 3 - lint and tests

Only runs if Pass 2 is clean.

- `php -l` on every `.php` file under `classes/Modules/`
- `php tests/lexware_payload_dump.php` if present
- XRechnung arithmetic, endpoints, prepaid amounts, project-specific accounts and Lexware archive handoff (offline, PDO SQLite)

### Push

Only runs if all three passes are clean. `production-candidate` is
checked to contain the freshly fetched `upstream/1.14.beta`, then force-pushed
onto `origin/production` via `--force-with-lease`. Upstream is always the build
base; the workflow never automatically rebases or force-pushes feature branches.
Merge conflicts require a targeted update of the affected feature branch.

### Failure handling

On any failure:

1. A GitHub issue is created with a consolidated list of all problems
   across all passes (conflicts, lint errors, test failures)
2. GitHub sends its default failure notification email to the repo owner
3. The `production` branch is **not** updated - the last known-good
   version stays live

## Editing the manifest

Add or remove branches in `.github/integration-branches.txt`. Lines
starting with `#` and blank lines are ignored. Order matters for Pass 2 -
put foundational branches first. Update `.github/integration-dependencies.json`
in the same branch when adding or changing a dependency.
The CI branch must remain first and the
production remote override must remain last.

**The `feature/ci-workflow` branch must stay in the manifest**, otherwise
the workflow files would be lost on the next rebuild (production is built
from upstream, which does not contain `.github/workflows/*`).

To edit the manifest:

1. Check out `feature/ci-workflow`
2. Edit `.github/integration-branches.txt` and dependencies if needed
3. Commit and push
4. The change takes effect on the next manual trigger; pushing starts no build

Run local checks from a checkout based on the control branch. Local mode
uses HEAD for the control entry and local branches for the other topics.
Source checks use fetched origin refs, including when
a local PR checkout is behind. No network access or GitHub output is used.

```bash
python3 .github/scripts/validate-integration.py --local
python3 -m unittest discover -s .github/scripts/tests -v
```

Omit `--local` to validate the fetched origin refs just as CI does.

After an unpublished rebase, use `--local-rebase` to check HEAD against the
local control branch and validate sources locally. Each required source
needs a local branch. Retired sources still require their integrated
commits in the local topics. CI continues to use origin.

## Manual trigger

1. Go to the *Actions* tab
2. Pick *Build Production* in the left sidebar
3. Click *Run workflow* (top right)
4. Select branch `feature/ci-workflow` and click *Run workflow* so the latest
   workflow definition is used. This run also updates `production` on success.

## Troubleshooting

### "Manifest contains no branches"

The file exists but has no uncommented non-blank lines. Check
`.github/integration-branches.txt` on `feature/ci-workflow`.

### "Branch origin/X does not exist on remote"

The manifest lists a branch that has been deleted on the remote. Either
restore the branch or remove it from the manifest on `feature/ci-workflow`.

### Workflow keeps failing on a feature branch

Rebase that feature branch on the current `upstream/1.14.beta` manually:

```bash
git fetch upstream
git checkout feature/xyz
git rebase upstream/1.14.beta
# resolve conflicts
git push --force-with-lease
```

Then re-run the workflow.

### "Production build failed" issue without push

Expected: the workflow created the issue *because* it did not push. The
`production` branch still holds the previous successful build. Fix the
listed issues, then re-run.

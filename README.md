# ci-workflows

Reusable GitHub Actions workflows shared across all my projects.

## semgrep

Runs Semgrep and/or Gitleaks on every PR and push to `main` in a single job, and uploads the Semgrep SARIF as an artifact. Where Semgrep's cloud app already scans each PR, set `semgrep: false` to run Gitleaks only.

### Caller example

```yaml
name: Semgrep

on:
  pull_request:
    branches: [main]
  push:
    branches: [main]
  workflow_dispatch:

concurrency:
  group: semgrep-${{ github.ref }}
  cancel-in-progress: true

jobs:
  call:
    uses: johncbaker/ci-workflows/.github/workflows/semgrep.yml@v1
    with:
      semgrep: false
      gitleaks: true
      runs-on: '"avrea-ubuntu-24.04-2-vcpu"'
```

No secrets needed.

### Inputs

| Input | Default | Description |
|---|---|---|
| `semgrep` | `true` | Run the Semgrep scan; `false` runs Gitleaks only |
| `stakker-ingest` | `false` | No longer used; kept so callers that still pass it don't break |
| `semgrep-version` | `1.183.0` | Pinned Semgrep release, installed into a cached virtualenv |
| `gitleaks` | `false` | Also run Gitleaks over the new commits (PR or push range) in the same job |
| `runs-on` | `'"ubuntu-latest"'` | Runner label(s) as a JSON-encoded string |

One job covers both scanners, so repos that also used a separate `gitleaks.yml` should pass `gitleaks: true` here and delete that file. On pull requests Semgrep is diff-aware (only new findings); pushes to `main` run a full scan.

## promote

Force-pushes a tagged commit onto a long-lived deploy branch (default `production`). Use this to trigger a deploy pipeline that watches the `production` branch. The caller owns the tag-pattern trigger and the concurrency group.

### Caller example

```yaml
name: Deploy

on:
  push:
    tags: ['v*']

concurrency:
  group: promote
  cancel-in-progress: false

jobs:
  call:
    uses: johncbaker/ci-workflows/.github/workflows/promote.yml@v1
    permissions:
      contents: write
```

Caller **must** grant `contents: write` — the reusable workflow force-pushes to the target branch and cannot escalate beyond the caller's permissions.

### Inputs

| Input | Default | Description |
|---|---|---|
| `target-branch` | `production` | Branch to force-push the tagged commit to. |
| `runs-on` | `'"ubuntu-latest"'` | Runner label(s) as a JSON-encoded string. |

## jev-check

An action that tries a new version of Jev (TypeSafe) before an app moves to it. It runs the app's own cases on the model the app uses now and on the new one, five times each because answers near a threshold can flip between identical requests, and fails if the new model gets a case right less often. The report is in the run's summary.

Each repo keeps its cases beside the code they test, with a command that runs them through the app's real questions and thresholds. `jev-check/check.php` describes what the command must write. The cases must be made up, never real customer data.

### Caller example

```yaml
name: Jev check

on:
  workflow_dispatch:
    inputs:
      model:
        description: The version to try, e.g. jev-1.16.0
        required: true

jobs:
  check:
    runs-on: ubuntu-latest
    permissions:
      contents: read
    steps:
      - uses: actions/checkout@v7
      # ...set up the app...
      - uses: johncbaker/ci-workflows/jev-check@<commit sha>
        env:
          TYPESAFE_API_KEY: ${{ secrets.TYPESAFE_API_KEY }}
        with:
          model: ${{ inputs.model }}
          command: php path/to/cases.php
```

It runs the same way on a laptop: `php jev-check/check.php jev-1.16.0 'php path/to/cases.php'` from the app's folder, with the key in the environment. After changing `check.php`, run `php jev-check/test.php`.

# Candidate-library capacity and sequential batch planning

This read-only tool consumes a previously authorized inventory JSON through stdin. It never opens paths listed in the report, reads original PDFs, fetches links, connects to a database, changes hosting, imports, compresses, deletes or publishes manuals. All development inputs are synthetic. Actual client intake remains deferred.

```sh
python3 scripts/manuals-intake-capacity.py \
  --capacity-bytes 10000000000 --used-bytes 3000000000 \
  --reserve-bytes 1000000000 --upload-limit-bytes 2097152 \
  --batch-bytes 268435456 < inventory.json > capacity-plan.json
```

These example values are assumptions, not verified FAS capacity, current usage or PHP limits. Decimal 10 GB is 10,000,000,000 bytes, not 10 GiB. Supply the actual effective upload limit: the importer ceiling is 50 MiB, but the host may allow less. Capacity must describe the relevant storage budget, not an unrelated advertised plan. All options and output byte counts are integer bytes.

## What it calculates

Every verified inventory candidate counts as one new stored original. Identical hashes, hard links and duplicate groups **do not reduce this total**, because the current importer does not deduplicate stored originals. No unsafe duplicate-reuse prototype is involved.

The proposed order is descending size, then path for deterministic ties. For serial processing, each file's estimate is `existing usage + earlier stored originals + 2 × current file size`: one destination copy and one full temporary upload copy are assumed on the same capacity budget. The peak is the largest of those values and initial usage. A descending order minimizes that simple model's temporary-copy peak; this is not a parallel scheduler. Transfer batches group only individually eligible consecutive candidates by the chosen byte budget without implying multiple files can be uploaded together. A candidate bigger than either the effective upload limit or the batch limit appears in `blocked_files`, never in a transfer batch. Neither partial eligibility nor a fitting batch is an import instruction. The conservative total and peak still model all candidates, including blocked ones.

The operator's required reserve is added to the modeled peak. Reserve must cover filesystem block allocation, database and logs, unrelated site growth, repeated/failed requests and concurrent work. The tool cannot measure or guarantee those costs. If temporary files are on another device, this same-budget model may overestimate the site's quota use; do not subtract storage without verifying the real arrangement. Capacity and inventory can become stale before any eventual import.

`candidate_plan_fits` is true only for a complete inventory whose **candidate subset** fits the supplied model and whose candidates fit both effective upload and batch limits. It is not whole-library or import readiness. Excluded counts remain explicit: videos, oversized PDFs, non-PDFs and other exclusions are not scheduled, even when this field is true. Incomplete inventories always return false and exit 2, while still giving estimates for observed candidates. Excluded/unobserved files may need separate owner decisions. Candidate header/hash checks do not establish full PDF validity, rights or compatibility.

`additional_stored_bytes`, `final_used_bytes`, `peak_used_bytes`, `required_capacity_with_reserve` and `capacity_shortfall_bytes` make the storage boundary visible. `blocked_files` names candidate limit issues; `batches` preserves the advisory serial order of individually eligible candidates only. `batch_eligible_candidate_count`, `batch_eligible_candidate_bytes` and `blocked_candidate_bytes` reconcile the candidate subset explicitly. `review_required_files` separately lists metadata labels for oversized PDFs, common image scan extensions and common archives with observed bytes when known. They are neither opened nor validated and are never transfer candidates. Videos remain excluded and summarized only. Other excluded types retain their counts in `excluded_counts`. No review label or field authorizes any action.

## Separate page-only reader storage budget

The original-only model is insufficient to estimate the complete active reader. The accepted page-only runtime stores the private original **and** independently generated WebP page files, a page manifest and any reviewed text. Their byte size cannot safely be estimated from the PDF byte count.

For a separate candidate-and-reader estimate, an operator may add a `reader_asset_budgets` array to the authorized input inventory. Every entry must match one existing candidate's exact relative path and source SHA-256, for example:

```json
{
  "reader_asset_budgets": [
    {
      "path": "example/manual.pdf",
      "sha256": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
      "retained_bytes": 4000000,
      "transfer_overlap_bytes": 5000000
    }
  ]
}
```

The example values are not observations or FAS assumptions. `retained_bytes` is the operator-supplied aggregate byte budget for that candidate's complete page set, manifest and any retained reviewed text. It must be a positive integer. `transfer_overlap_bytes` is the additional same-budget temporary/archive/extraction/rollback allowance beyond the retained sets for **one edition's** serial transfer; explicit zero is permissible only if independently verified. A shared multi-edition transfer or concurrent stages are not covered. Base `used_bytes` must account for existing retained versions. Do not subtract any old copies without verifying the actual storage lifecycle.

The tool does not inspect generated files, authenticate budgets, infer compression or establish complete library readiness. A missing array preserves original-only behavior. A supplied partial array is reported as partial, with known budgeted counts/bytes but no combined fit result. Duplicate, noncandidate, wrong-digest and invalid numeric records are rejected; identical hashes on separate paths still represent independent sets.

When every observed candidate has one exact budget entry, `reader_asset_plan.combined_required_capacity_with_reserve` is the larger of the existing original-upload peak or `existing usage + all newly stored originals + all newly retained reader assets + largest additional per-edition transfer overlap`, plus the same supplied reserve. This deliberately conservative serial host model prevents a later large transfer from relying on unverified deletion of prior assets. The combined fit flag also requires a complete observed inventory and that no original candidate is blocked; exclusions still remain outside all estimates. A complete budget with insufficient capacity reports the exact shortfall. A missing/partial budget returns null for combined capacity, shortfall and fit rather than implying zero generated storage.

Off-host rendering and actual host billed/physical free space are separate. The existing WebP generator has its own measured 1 GiB free-space reserve and explicit output byte limit; this script neither runs it nor verifies those prerequisites. Actual generation receipts, staging/archive overlap, backup/rollback and reader availability must be checked in the authorized implementation environment.

## Input and execution bounds

JSON input is limited to 32 MiB and 100,000 records, with relative path labels up to 4,096 characters. Paths are labels only and are never opened. Malformed JSON, invalid versions/limits/digests/paths, duplicate path labels, inconsistent candidate totals and inconsistent completeness are rejected without echoing raw parser messages. Booleans are not integer limits. Unknown record status values are rejected. The inventory is structurally checked, not authenticated or re-hashed; a dishonest report can still contain dishonest observations.

The program uses Python's standard library, has no network operations and emits JSON to stdout. Without optional reader budgets, exit 0 retains the original-only fitting-candidate contract. If reader budgets are supplied, exit 0 additionally requires complete coverage and a fitting combined estimate; exit 2 means invalid input or a non-fitting/partial requested plan. No fixed wall-clock deadline is claimed. Source tests use metadata and temporary synthetic JSON only, including exact capacity boundaries, two-copy peaks, all-duplicate inputs, partial inventories, effective host limits, malformed/oversized input, exact source-bound reader budget coverage, independent generated-storage shortfall and exact boundary tests, and exhaustive four-file order comparisons.

## Advisory archive metadata review (separate operation)

An archive review label is still excluded from all candidate batches. For a separately authorized local ZIP, the following optional read-only command reviews bounded central-directory metadata only:

```sh
python3 scripts/manuals-intake-capacity.py --review-archive /authorized/synthetic-example.zip
```

The path is explicitly supplied by the operator; this command never consumes paths from the inventory. It does not extract, decompress or read member payload, validate a local member header, verify CRCs or hashes, identify actual PDFs, run nested archives, or authorize import. A successful `metadata_review_only` result simply records declared byte/count totals and PDF/archive filename-extension counts. It does not change the capacity estimate or establish that an archive or any member is safe or usable. No member names or raw errors are returned. Other file types (including RAR) are explicitly unsupported and are not opened; they require separate review. No actual intake files were used in development.

The conservative fixed review ceilings are 512 MiB for the outer ZIP, 8 MiB for central metadata, 10,000 entries, 50 MiB declared per member, 1 GiB declared aggregate and a 100:1 declared expansion ratio. Only single-disk ordinary ZIP storage and Deflate are considered; ZIP64 and other compression methods are unsupported. Bounds and record counts are checked before allocating the standard library's central-entry objects. Suspicious path traversal, absolute/drive paths, ambiguous path names, duplicate or conflicting normalized names, member symlinks/special types, encryption and resource-limit violations block review. Nonregular or final-component symlink archive paths are rejected; a file changing during inspection blocks the result. These checks are deliberately restrictive and are **not** an extraction safety guarantee. A separate authorized extraction stage would need its own controls for local headers, overlapping member data, decompression/CRC, actual limits and contents, then normal independent PDF, provenance, backup and storage review. Exit 0 denotes only metadata review completed; exit 2 denotes blocked or unsupported metadata, not removal or repair. Neither outcome authorizes extraction or any change.

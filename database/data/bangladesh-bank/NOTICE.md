# Bangladesh bank and branch data — provenance

Bundled here so production never depends on an external attachment or a
re-fetch at runtime.

- **File**: `bdbanks.json` (1,432,711 bytes, sha256
  `224b2852ffe5a30e846c4b4cff2dbaa2bd345603a2b0a25e78db0ea245de5104`), received
  as a chat attachment on 2026-12-19 and bundled byte-identical. It replaces
  the three earlier files (`bangladesh_bank_branches_website.json`,
  `_flat.json`, `_audit.json`), whose data is no longer used anywhere.
- **Generated**: 2026-09-06 (`generated`).
- **Holds**: 63 banks (61 payable), 11,426 branches, 64 districts — the file's
  own `counts`, which the importer checks against what the file actually
  holds before writing anything.
- **Shape**: `banks[]`, each with `code` (three-digit BEFTN bank code),
  `name`, `payable`, an optional `payable_reason`, a `source` (`url`,
  `checked` date, `kind` — `first_party` for the bank's own branch list,
  `bach_table` for the published BACH routing table) and its `branches[]`
  (`routing`, `name`, `district`). Every routing number is nine digits,
  starts with its bank's code, and is unique across the file.
- **Not payable**: Bangladesh Bank (`025`) and the Office of the Controller
  General of Accounts (`405`) — clearing houses and ministry accounting units
  nobody holds an account at. Their rows are imported but never offered in a
  payout-method form. The ten CGA ministry units have no district.
- **What a re-import does**: every bank and branch in the file is written
  exactly as the file says it; fields the file does not carry (a branch's
  code, SWIFT code, address and contact details, a bank's aliases) are
  cleared. A bank or branch the file no longer lists is deactivated, never
  deleted, because saved payout methods may still point at it.

## Known, reviewed name differences from `bd_locations`

Three of Bangladesh's districts have been officially renamed since
`bd_locations` was imported (from a different, independently pinned source —
see `database/data/bangladesh-location/NOTICE.md`), which kept the older
spelling. These three are the **only** normalized mismatches between the two
sources (see `App\Domain\Bank\DistrictAliases`, the single place this mapping
is declared and reviewed):

| Bank data (`bdbanks.json`) | `bd_locations.name_en` |
| -------------------------- | ---------------------- |
| `BARISHAL`                 | `Barisal`              |
| `CUMILLA`                  | `Comilla`              |
| `JHALOKATI`                | `Jhalakathi`           |

Every other district name matches after case/punctuation normalization alone
— no other alias exists, and the importer refuses to guess: a district it
cannot resolve through this list or a direct normalized match is reported as
unmatched.

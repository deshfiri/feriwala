# Store updates (D49, D51)

```
GitHub "Make store update" -> signed version -> POST /api/store-releases (signature is the proof)
Super Admin -> push to chosen stores (one at a time) -> release
release -> every auto-update store that is behind, one at a time; partners may "Update now"
Banij  -- POST /banij/update (signed, says only "look") -->  store
store  -- GET /updates, /updates/{v}/chunks/{n} -->  Banij
store  -- POST /updates/report -->  Banij
```

## Set up, once

1. In the storefront repository: `php scripts/release-key.php`. It saves the private key on GitHub (environment
   `store-updates`) and writes one copy to keep offline. **Losing it means updating every store by hand.**
2. Commit `config/updates.php` (it now holds the public key).
3. In Banij's `.env`: `STORE_UPDATE_PUBLIC_KEYS=<the public key>`, then `php artisan config:cache`.
4. Install that storefront version on every store by hand, once.

## Making and sending a version

Raise `VERSION`, merge to `main`, run **Make store update** on GitHub, then in Admin -> Websites -> Store updates:

1. **Try it**: select a test store (or several) and push. Stores update one at a time.
2. **Release** once it has worked somewhere. Stores with auto-update on (the default) then get it one at a
   time, and partners see "Update available" with an **Update now** button on their website page.

A batch stops by itself after 3 failures in a row; **Carry on** needs the two-step code. Ending a release batch
takes the release back. Auto-update can be switched per store by the partner, or in bulk from the stores list.

## What a store does

check -> download -> unpack -> back up its data -> swap -> test its pages -> keep, or go back. The public page shows
"back in a moment" from the swap until the test is over (about four seconds when measured on one machine).
Notes are in `storage/app/updates`; the version before is kept there, and the last two copies of the data.

| Result                  | Meaning                                                   |
| ----------------------- | --------------------------------------------------------- |
| Left alone              | Its files were changed, or it was closed                  |
| Update by hand          | Its hosting does not allow it, or it needs a newer PHP    |
| Back on the old version | The new one failed at this store                          |
| No answer               | Banij could not reach it, or it turned Banij away 3 times |

Banij waits on the line (`STORE_UPDATE_ASK_WAIT`, 40 s) while a store from 1.4.2 on does its work, and asks again
at once when it says there is more. Nothing is left to run after the answer, which shared hosting (LiteSpeed/cPanel)
may stop. Older stores answer at once and work afterwards, as before.

Settings: `config/store_updates.php` (`STORE_UPDATE_AT_ONCE`, `STORE_UPDATE_STOP_IN_A_ROW`). Needs a worker on the
`webhooks` queue and the scheduler; the page warns when either has gone quiet.

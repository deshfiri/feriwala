# Store updates (D49)

```
GitHub "Make store update" -> signed version -> POST /api/store-releases (signature is the proof)
Super Admin -> test store -> all stores (10 -> 100 -> rest)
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

Raise `VERSION`, merge to `main`, run **Make store update** on GitHub, then use Admin -> Websites -> Store updates.

## What a store does

check -> download -> unpack -> back up its data -> swap -> test its pages -> keep, or go back. The public page shows
"back in a moment" from the swap until the test is over (about four seconds when measured on one machine).
Notes are in `storage/app/updates`; the version before is kept there, and the last two copies of the data.

| Result | Meaning |
|---|---|
| Left alone | Its files were changed, or it was closed |
| Update by hand | Its hosting does not allow it, or it needs a newer PHP |
| Back on the old version | The new one failed at this store |
| No answer | Banij could not reach it |

Settings: `config/store_updates.php`. Needs a worker on the `webhooks` queue and the scheduler, both already there.

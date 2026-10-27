# Referrer reduction after upgrading

Upgrading: two migrations reduce the referrers already stored, in chunks: `add_last_referrer_url_to_url_manager_not_found_opportunities_table` for 404 opportunities and `reduce_stored_redirect_hit_referrers` for redirect hits. Any value that cannot be reduced to a valid http(s) page (for example `android-app://`) is discarded. Release code that predates the reduction can still write raw values between running the migration and switching to the new release, so run `php artisan url-manager:reduce-referrers` once after the deploy has fully switched. It is idempotent, works in chunks of 500 rows and is safe while the site is serving.

Run the reduction command in the owning installed application after the release switch:

```bash
php artisan url-manager:reduce-referrers
```

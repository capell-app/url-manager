Bookmarked addresses that have changed can still reach the right page. In Redirects you add a rule for where an old address should go, one at a time or from a CSV file. A rule can match one exact address, everything under a path, or a pattern, and send visitors on permanently or temporarily or mark the address as gone. A rule never overrides a page that exists.

After installing, run the database migrations, which create the storage for rules and visits. Keep the Laravel scheduler, the server's timer for repeating jobs, running to tidy old visit data every day.

Changing a page's web address adds a rule from the old address to the new one. Moving a parent page adds one for the pages beneath it. Automatic rules follow the page's own site, and a CSV file can name a site per rule. A rule you add in the form applies across all your sites. Anyone who can see Redirects sees every rule for every site and can export them, so give that permission only to those who look after every site.

Broken links lists addresses visitors reached that did not exist. Each shows its hits, the last page that linked to it and when it was last seen, with a button to turn it into a redirect.

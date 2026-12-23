# Moving a domain's DNS to another provider

The domain stays registered where it is; only the name servers that answer for
it change. Every record is copied as it is, so nobody notices: neither visitors
nor the servers that send the site mail. `compare-dns-zones` proves the copy
before the change.

## In this order

1. **DNSSEC off**, at the registrar, if the domain has it. The registry holds a
   fingerprint of the key the present provider signs with, and the resolvers
   that check it would refuse the next one's answers. The fingerprint has to
   have expired everywhere: wait a day.
2. **The zone at the new provider**, with every record of the old one. At
   Cloudflare each is *DNS only* (a grey cloud), except the ones meant to go
   through it. It finds most records by itself and misses names it does not
   guess: compare the number of records in both panels.
3. **The comparison**, with a name server of each:

   ```bash
   infrastructure/scripts/compare-dns-zones \
     --from launch1.spaceship.net --to NAME.ns.cloudflare.com --target tits-guru
   ```

   For a domain that is no target's own, the names are given:

   ```bash
   infrastructure/scripts/compare-dns-zones \
     --from ns10.uadns.com --to NAME.ns.cloudflare.com --domain myprojects.pp.ua \
     --name www --name mail --name ftp --name staging --name '*.staging' \
     --name stg --name '*.stg'
   ```

   It asks each provider's own server, not the public ones, so it works before
   anything has changed. Go on only when it ends with `0 different` and says
   nothing of DNSSEC.
4. **The name servers**, at the registrar. The registry tells of the change
   within the hour for most names; until a resolver has asked again it goes on
   with the old ones, which answer the same.
5. **The old zone stays.** It is the way back: should the new provider fail or
   close the account, the registrar is given the old name servers again. A record
   changed at one is changed at the other; the comparison finds the ones that
   were not.

## What it does not see

A zone cannot be listed from outside. A record under a name that neither the
repository nor `--name` gives is not compared. For a target the names come from
the registry and the mail contracts: its hosts, its MX host, the host mail is
sent from, the bounce and reply domains, the DKIM key, DMARC, MTA-STS and TLS
reports.

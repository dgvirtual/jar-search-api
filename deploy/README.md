# Deployment files

Files in this directory are copied to servers that do not run this application.

## `getfile.php` — scraping proxy for the other hosts

The individual-enterprise name harvester spreads its requests over several hosts
so that every host contributes its own IP address to the registry's daily limit
of 100 requests. Those hosts serve this proxy: it fetches a Centre of Registers
page and returns it.

| | |
|---|---|
| Source (maintained here) | `deploy/getfile.php` |
| Served by this application as | `/getfile`, `/getfile.php` — `app/Controllers/Proxy.php` |
| Needs on the target host | PHP 7.4+, the `curl` extension (recommended) |
| Needs a framework? | No — the file is self-contained |

### Deploying to a host

```bash
scp deploy/getfile.php user@religija.lt:~/public_html/getfile.php
```

then set the shared secret **on that host** — either

* as the `PROXY_API_KEY` environment variable (an Apache `SetEnv` line, a php-fpm
  `env[...]`, or `putenv` in a bootstrap), or
* as a line in a `.env` file next to the script (or one or two directories
  above it):

  ```
  PROXY_API_KEY='the-shared-secret'
  ```

The key must be the same as `jar.proxyApiKey` in this application's `.env`.
When it is missing the endpoint answers `500 Error: proxy API key is not
configured` — that is what the copies on `religija.lt` and `krizesiveikimas.lt`
currently report.

### Using the copy

Add the URL of the deployed copy to the proxies of this application:

```dotenv
jar.scrapProxies.proxy_religija = 'https://religija.lt/getfile.php?apikey=PROXY_API_KEY&url='
```

and that is all: the harvester rebuilds its proxy list from `.env` on every
run, so the new proxy is used by the next `php spark jar:scrape`. To check what
the scraper sees:

```bash
php spark jar:proxies                 # show the state of every proxy
```

The `BASE_URL` and `PROXY_API_KEY` placeholders in the configured proxy URLs are
replaced by the application URL and the proxy key respectively.

### Request format

```
GET /getfile.php?apikey=<shared secret>&url=<url encoded registry URL>
```

| Answer | Meaning |
|---|---|
| `200` + `text/html` | the page of the registry |
| `401` | `apikey` missing or wrong |
| `400` | `url` missing, not HTTPS, or not a `registrucentras.lt` address |
| `405` | any method but `GET` / `OPTIONS` |
| `502` | the registry did not answer, answered with an error, or with something that is not HTML |

Only `https://registrucentras.lt` and its subdomains are fetched (no credentials,
no other port, no fragment), and redirects are not followed — that keeps the
endpoint from being turned into an open proxy.

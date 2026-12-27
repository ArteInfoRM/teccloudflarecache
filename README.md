# Tec Cloudflare Cache

Tec Cloudflare Cache is a module by Tecnoacquisti.com® for PrestaShop 1.7.x / 8.x / 9.x.
It provides Cloudflare cache purge, connection verification, safe synchronization
with full PrestaShop cache clears and individual catalog updates, and an optional minimal Cache Rule manager.

## Requirements

- PrestaShop 1.7.x / 8.x / 9.x (minimum 1.7.0).
- A Cloudflare API Token scoped to the selected zone.
- `Zone > Zone > Read` to verify the selected zone.
- `Zone > Cache Purge > Edit` for purge operations.
- `Zone > Cache Rules > Edit` to apply bypass rules.

The module does not use account-level Rulesets or Filter Lists. Restrict the
token to the single Cloudflare zone managed by this PrestaShop installation.

## Safety model

Cloudflare operations are optional. If credentials are absent or an API request
fails, PrestaShop cache clearing continues normally. The module records only
short diagnostic outcomes in the PrestaShop log and never logs API tokens.

The Rule Manager only creates rules identified with the `teccloudflarecache:`
prefix and preserves other Cloudflare Cache Rules. Cloudflare Free allows ten
Cache Rules in total; the module validates the available capacity before it
submits changes.

## Configuration

Enter the API Token, Zone ID, and zone name. The token is rendered as a mask
after saving. Enable synchronization only after the connection test succeeds.

### Cache synchronization

The full-clear switch follows the **Clear cache** action on the Performance page
and the native full cache clearer. Clearing a single Smarty template, clearing
compiled files alone, or saving performance settings leaves the zone intact.
The manual **Purge everything** button remains available independently.

In multistore, select each shop separately to save its token and Zone ID and
test the connection. PrestaShop configuration inheritance still applies.
Leave global credentials empty when shops use separate zones.

- A full PrestaShop cache clear targets active shops in the selected shop,
  group or all-shops context where the module and full-clear switch are enabled.
- Manual **Purge everything** targets configured shops in the same scope even
  when automatic synchronization is off. Select one shop to limit the action.
- A shared zone receives one request using the first eligible shop's credentials.
  A zone purge affects every site in that zone. A failure does not stop other
  zones. Select a shop to review its last purge status.

A separate switch enables exact URL purges after product and category updates,
including product writes through the webservice. It defaults to off, including
on upgrade. Each affected shop sends its current canonical page URLs for its
active languages within its configured zone. Repeated URLs in the same request
are grouped. Generic invalidations without an identifiable public resource
are skipped. Previous slugs, filtered pages, related listings and variants
with custom Cloudflare cache keys are outside this URL set.

### Cache status monitoring

The Test storefront cache action reads the `CF-Cache-Status` and `Age` response
headers. For a local Docker installation, the PrestaShop hostname may not be
proxied through Cloudflare. In that case, set Cache status URL to an absolute,
public URL in the selected Cloudflare zone, for example:

```text
https://www.example.com/
```

If Cloudflare does not serve the configured URL, the module reports that the
cache status header is unavailable instead of treating this as a module error.

To exclude URLs from cache, enter one absolute URL or trailing-path wildcard
per line, for example:

```text
https://www.example.com/mag/*
https://www.example.com/private-document.pdf
```

The host must match the configured zone or one of its subdomains. Query strings,
fragments, credentials, ports, and wildcard characters outside the final path
position are rejected.

The optional Back Office exclusion is only applied when the current PrestaShop
hostname belongs to the configured Cloudflare zone. It creates an exact-host
rule for the current Back Office directory, including any PrestaShop base path.
This prevents a local or staging store from changing rules for an unrelated
production zone.

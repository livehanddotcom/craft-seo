# Security policy

This policy covers the LiveHand SEO plugin for Craft CMS.

## Reporting a security problem

Please report security problems privately, not in a public issue:
- on GitHub, with the [private report form](https://github.com/livehanddotcom/craft-seo/security/advisories/new);
- or by email to [security@livehand.com](mailto:security@livehand.com).

Not sure whether it's a security problem? Please report it privately anyway.

Include:
- your LiveHand SEO, Craft and PHP versions;
- what an attacker could do, and what they'd need first: nothing, an account, or a certain permission;
- the steps to reproduce it.

Only test on a site of your own, and leave passwords, license keys and other people's data out of the report.

## What happens next

1. We answer within 3 business days. If you hear nothing by then, please email us, in case your report got lost.
2. We try to reproduce the problem, then tell you what we found and how serious we think it is.
3. We fix it, and keep you updated until the release with the fix is out.
4. We publish the details in a security advisory 30 days after that release, so that sites have time to update. Please don't share any details before then.

We'll credit you in the advisory if you like. We don't pay rewards for reports.

## Supported versions

| Version | For | Security fixes |
|---|---|---|
| 2.x | Craft 6 | Yes |
| 1.x | Craft 5 | Yes |

A fix always comes in a new release. Older releases don't get one of their own, so please keep the plugin up to date.

## Severity

This is how we rate security problems, and how soon we recommend updating:

| Severity | What it means | When to update |
|---|---|---|
| Critical | Anyone could take over a site or read its private data, without an account | Right away |
| High | The same, but it takes an account or special circumstances | Within 30 days |
| Moderate | The damage is limited, or an attack is hard to carry out | Within 90 days |
| Low | Little could go wrong | When it suits you |

## What this policy doesn't cover

- Anything that only an admin can do.
- What a permission is meant to allow. People who can manage redirects can send visitors to any address, for example.
- What the plugin makes public on purpose, such as sitemaps, `robots.txt`, `llms.txt` and the Markdown versions of pages. If something gets in there that should have stayed out, we do want to know.
- Results from a scanner or an AI tool that nobody has reproduced.
- Problems in Craft, another plugin or a library. Please report those to the people who make it. For Craft, that's [craftcms.com/security](https://craftcms.com/security).

#!/usr/bin/env python3
"""Checks the ad-blocking measurement's assumptions against the filter lists ad blockers ship.

    python3 -I tests/e2e/adblock/filterlists.py <empty-download-dir> [site-host]

1. The decoy's class names are hidden by generic element-hiding rules (so a blocker that filters page
   elements hides it), and no list un-hides them for the site.
2. Both ad requests the check makes are blocked (so a blocker that filters requests refuses them), and no
   exception list (Acceptable Ads included) lets either through. (That Brave's standard Shields refuse
   the second one is checked in real browsers by fresh-browsers.mjs.)
3. The counter's own beacon is NOT blocked (or readers with blockers would never be counted at all).
4. No anti-adblock rule for the site (or every site) aborts the counter's inline script: an
   abort-current-script rule whose needle the script contains, or one with no needle on a property the
   script touches, would stop the count itself. The script is printed by print-counter-script.php (PHP).
   Rules that make a blocked request look answered (no-fetch-if) are listed for review: they would hide
   the request check.

A small matcher for the network-filter syntax these lists share (||, |, ^, *, regex filters, $third-party,
$domain=, request types, @@ exceptions); not a full engine, so it prints every rule it matched for review.
Downloads the lists into <empty-download-dir> (data only). Prints PASS/FAIL; exit 1 on a failure.
"""
import os
import re
import subprocess
import sys
import urllib.request

LISTS = {
    'EasyList': 'https://easylist.to/easylist/easylist.txt',
    'EasyPrivacy': 'https://easylist.to/easylist/easyprivacy.txt',
    'uBO filters': 'https://ublockorigin.github.io/uAssets/filters/filters.txt',
    'uBO privacy': 'https://ublockorigin.github.io/uAssets/filters/privacy.txt',
    'AdGuard Base': 'https://filters.adtidy.org/extension/ublock/filters/2.txt',
    'AdGuard Tracking': 'https://filters.adtidy.org/extension/ublock/filters/3.txt',
    'Acceptable Ads': 'https://easylist-downloads.adblockplus.org/exceptionrules.txt',
}

# Kept in step with src/Counter/AdBlock.php (DECOY_CLASSES, AD_PROBE, AD_PROBE_2) and Endpoint::ROUTE.
DECOY_CLASSES = ['Banner300x250', 'Ad728x90', 'AdvertisementTop', 'ad--300x250', 'SponsoredLinksPanel', 'AdsBoxTop', 'AdBox728']
AD_PROBE = 'https://pagead2.googlesyndication.com/pagead/show_ads.js'
AD_PROBE_2 = 'https://tpc.googlesyndication.com/sodar/sodar2.js'
BEACON_PATH = '/wp-json/precision-analytics/v1/c'
GOOGLE_TAG = 'https://www.googletagmanager.com/gtag/js?id=G-TEST123'

PRINT_SCRIPT = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'print-counter-script.php')
ABORT_SCRIPTLETS = {'acs', 'acis', 'abort-current-script', 'abort-current-inline-script',
                    'abort-current-script.js', 'abort-current-inline-script.js'}
FETCH_SCRIPTLETS = {'no-fetch-if', 'prevent-fetch', 'no-fetch-if.js', 'prevent-fetch.js'}

TYPE_ALIASES = {'xhr': 'xmlhttprequest', 'beacon': 'ping', 'css': 'stylesheet', 'frame': 'subdocument', 'doc': 'document'}
TYPES = {'script', 'image', 'stylesheet', 'object', 'xmlhttprequest', 'subdocument', 'ping', 'websocket', 'webrtc',
         'document', 'font', 'media', 'other', 'popup', 'generichide', 'genericblock', 'elemhide', 'inline-script', 'inline-font'}
# Options that make a rule do something other than block a request outright: such a rule is skipped.
NON_BLOCKING = {'csp', 'removeparam', 'redirect-rule', 'replace', 'header', 'permissions', 'urltransform', 'popup',
                'cookie', 'stealth', 'hls', 'jsonprune', 'urlskip', 'uritransform', 'to', 'denyallow', 'popunder'}


def fetch(dest):
    texts = {}
    for name, url in LISTS.items():
        path = os.path.join(dest, re.sub(r'\W+', '-', name.lower()) + '.txt')
        if not os.path.exists(path):
            req = urllib.request.Request(url, headers={'User-Agent': 'filterlist-check'})
            with urllib.request.urlopen(req, timeout=60) as r, open(path, 'wb') as f:
                f.write(r.read())
        texts[name] = open(path, encoding='utf-8', errors='replace').read().splitlines()
    return texts


def host_of(url):
    return re.sub(r'^[a-z]+://', '', url).split('/')[0].split('?')[0].lower()


def domain_match(host, dom):
    return host == dom or host.endswith('.' + dom)


def to_regex(pattern):
    if len(pattern) > 2 and pattern.startswith('/') and pattern.endswith('/'):
        return pattern[1:-1]
    out, i = '', 0
    if pattern.startswith('||'):
        out, i = r'^[a-z][a-z0-9+.-]*://([^/?#]*\.)?', 2
    elif pattern.startswith('|'):
        out, i = '^', 1
    end = ''
    if pattern.endswith('|') and len(pattern) > i:
        pattern, end = pattern[:-1], '$'
    for ch in pattern[i:]:
        out += '.*' if ch == '*' else r'(?:[^A-Za-z0-9_\-.%]|$)' if ch == '^' else re.escape(ch)
    return out + end


def parse_network(line):
    """(is_exception, regex, options dict) or None for a line that isn't a request filter."""
    line = line.strip()
    if not line or line[0] in '![' or re.search(r'#[@?$%]?#|#@\$#|#\+js|\$\$', line):
        return None
    exc = line.startswith('@@')
    if exc:
        line = line[2:]
    pattern, opts = line, ''
    m = re.match(r'^(/.+/)\$(.+)$', line) if line.startswith('/') else None
    if m:
        pattern, opts = m.group(1), m.group(2)
    elif '$' in line and not line.endswith('/'):
        k = line.rfind('$')
        pattern, opts = line[:k], line[k + 1:]
    options = {'types': set(), 'not_types': set(), 'party': None, 'domains': [], 'not_domains': [], 'skip': False}
    for o in filter(None, re.split(r',(?![^/]*/)', opts)):
        name, _, val = o.partition('=')
        neg = name.startswith('~')
        name = TYPE_ALIASES.get(name.lstrip('~').lower(), name.lstrip('~').lower())
        if name in ('third-party', '3p'):
            options['party'] = 'first' if neg else 'third'
        elif name in ('first-party', '1p'):
            options['party'] = 'third' if neg else 'first'
        elif name in ('domain', 'from'):
            for d in val.split('|'):
                (options['not_domains'] if d.startswith('~') else options['domains']).append(d.lstrip('~').lower())
        elif name in TYPES:
            (options['not_types'] if neg else options['types']).add(name)
        elif name in NON_BLOCKING or name == 'badfilter':
            options['skip'] = True
    if options['skip'] or pattern in ('', '*'):
        return None
    try:
        rx = re.compile(to_regex(pattern), re.I)
    except re.error:
        return None
    return exc, rx, options


def site_match(site, dom):
    """A rule's domain against the site: example.com covers its subdomains; example.* any suffix."""
    if dom.endswith('.*'):
        return bool(re.match(r'^(.*\.)?' + re.escape(dom[:-2]) + r'\.[a-z.]+$', site))
    return domain_match(site, dom)


def scriptlet(line, site):
    """(name, args) for a uBO-syntax scriptlet rule (`domains##+js(name, args…)`) that applies to the site, else None."""
    m = re.match(r'^([^#]*)##\+js\((.*)\)\s*$', line.strip())
    if not m:
        return None
    domains = [d.strip().lower() for d in m.group(1).split(',') if d.strip()]
    inc = [d for d in domains if not d.startswith('~')]
    exc = [d.lstrip('~') for d in domains if d.startswith('~')]
    if any(site_match(site, d) for d in exc) or (inc and not any(site_match(site, d) for d in inc)):
        return None
    parts = [a.strip().strip('\'"') for a in re.split(r'(?<!\\),', m.group(2))]
    return (parts[0].lower(), [a.replace('\\,', ',') for a in parts[1:]]) if parts and parts[0] else None


def applies(o, req):
    if o['party'] and o['party'] != req['party']:
        return False
    if o['types'] and req['type'] not in o['types']:
        return False
    if req['type'] in o['not_types']:
        return False
    page = req['page']
    if any(domain_match(page, d) for d in o['not_domains']):
        return False
    if o['domains'] and not any(domain_match(page, d) for d in o['domains']):
        return False
    return True


def network_verdict(rules, req):
    blocks, excepts = [], []
    for name, line, (exc, rx, o) in rules:
        if rx.search(req['url']) and applies(o, req):
            (excepts if exc else blocks).append(f'{name}: {line.strip()[:160]}')
    return blocks, excepts


def main():
    if len(sys.argv) < 2:
        sys.exit(__doc__)
    dest, site = sys.argv[1], (sys.argv[2] if len(sys.argv) > 2 else 'www.example.com').lower()
    os.makedirs(dest, exist_ok=True)
    texts = fetch(dest)
    rules = []
    for name, lines in texts.items():
        for line in lines:
            p = parse_network(line)
            if p:
                rules.append((name, line, p))
    fails = 0

    def ok(cond, label, detail=''):
        nonlocal fails
        print(f'{"PASS" if cond else "FAIL"} {label}' + (f'\n     {detail}' if detail else ''))
        fails += 0 if cond else 1

    # 1. The decoy.
    hidden = {c: [] for c in DECOY_CLASSES}
    unhidden = []
    for name, lines in texts.items():
        for line in lines:
            s = line.strip()
            for c in DECOY_CLASSES:
                if s == f'##.{c}':
                    hidden[c].append(name)
                if re.match(r'^([^#]*)#@#\.' + re.escape(c) + r'$', s) and (s.startswith('#@#') or any(domain_match(site, d.strip().lstrip('~')) for d in s.split('#@#')[0].split(',') if not d.startswith('~'))):
                    unhidden.append(f'{name}: {s}')
    for c in DECOY_CLASSES:
        print(f'     .{c}: hidden by {", ".join(hidden[c]) or "nothing"}')
    for b in ('EasyList', 'AdGuard Base'):
        missing = [c for c in DECOY_CLASSES if b not in hidden[c]]
        ok(not missing, f'{b} hides every decoy class with a generic rule', ', '.join(missing))
    # uBlock Origin's own lists carry no generic hiding rules: it ships EasyList (and AdGuard Base) for those.
    ok(not unhidden, f'No list un-hides a decoy class (generically or on {site})', '; '.join(unhidden[:5]))

    # 2. The ad requests.
    for which, url in (('the ad request', AD_PROBE), ('the second ad request', AD_PROBE_2)):
        req = {'url': url, 'type': 'xmlhttprequest', 'party': 'third', 'page': site}
        blocks, excepts = network_verdict(rules, req)
        for b in blocks[:6]:
            print('     block  ' + b)
        for e in excepts[:6]:
            print('     except ' + e)
        ok(any(b.startswith('EasyList:') for b in blocks), f'EasyList blocks {which}')
        ok(any(b.startswith('AdGuard Base:') for b in blocks), f'AdGuard Base blocks {which}')
        ok(not excepts, f'No exception lets {which} through on {site}', '; '.join(excepts[:3]))

    # 3. The beacon (sendBeacon is a "ping", the fallback fetch an xmlhttprequest; first party).
    for kind in ('ping', 'xmlhttprequest'):
        req = {'url': f'https://{site}{BEACON_PATH}', 'type': kind, 'party': 'first', 'page': site}
        blocks, excepts = network_verdict(rules, req)
        live = blocks if not excepts else []
        ok(not live, f'The beacon ({kind}) is not blocked', '; '.join(blocks[:5]))

    # 4. Scriptlets that would stop the counter's script, or fake the probe's answer.
    php = os.environ.get('PA_E2E_PHP') or 'php'
    script = subprocess.run([php, PRINT_SCRIPT], capture_output=True, text=True, check=True).stdout
    ok(script.startswith('(function(){') and 'Banner300x250' in script, 'Printed the counter script with the checks on', script[:80])
    ok(not re.search('adsbygoogle', script, re.I), 'The script never spells "adsbygoogle"')
    aborts, fetches = [], []
    for name, lines in texts.items():
        for line in lines:
            sl = scriptlet(line, site)
            if not sl:
                continue
            fn, args = sl
            if fn in ABORT_SCRIPTLETS:
                aborts.append((name, line.strip(), args))
            elif fn in FETCH_SCRIPTLETS:
                fetches.append((name, line.strip(), args))
    hits = []
    for name, line, args in aborts:
        prop = args[0] if args else ''
        needle = args[1] if len(args) > 1 else ''
        if needle:
            hit = re.search(needle[1:-1], script) if len(needle) > 2 and needle.startswith('/') and needle.endswith('/') else needle in script
        else:
            hit = prop.split('.')[-1] in script if prop else False
        if hit:
            hits.append(f'{name}: {line[:180]}')
    print(f'     {len(aborts)} abort-current-script rules apply to {site} (or every site)')
    ok(not hits, f'No abort-current-script rule for {site} matches the counter script', '; '.join(hits[:5]))
    probe_fakes = [f'{name}: {line[:180]}' for name, line, args in fetches
                   if not args or not args[0] or any(part in AD_PROBE or part in AD_PROBE_2 for part in re.split(r'[\s|]+', args[0].replace('url:', '')) if part)]
    print(f'     {len(probe_fakes)} no-fetch-if rules could answer the probe for {site} (the request check would miss those readers)'
          + ''.join('\n       ' + f for f in probe_fakes[:10]))

    # And, for the record, the Google tag the GA4 check looks for.
    req = {'url': GOOGLE_TAG, 'type': 'xmlhttprequest', 'party': 'third', 'page': site}
    blocks, _ = network_verdict(rules, req)
    print('     Google tag blocked by: ' + (', '.join(sorted({b.split(':')[0] for b in blocks})) or 'none of these lists'))

    # Rules naming the site, for review (anti-adblock defusers would show up here).
    named = [f'{name}: {line.strip()[:180]}' for name, lines in texts.items() for line in lines
             if site.removeprefix('www.') in line.lower() and not line.startswith('!')]
    print(f'     {len(named)} rules name {site.removeprefix("www.")}' + ''.join('\n       ' + n for n in named[:25]))

    print('ALL PASS' if not fails else f'{fails} FAILED')
    sys.exit(1 if fails else 0)


if __name__ == '__main__':
    main()

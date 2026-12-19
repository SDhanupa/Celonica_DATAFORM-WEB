"""Checks an installation from outside, the way a browser meets it. It only reads, and signs in as nobody.

    python scripts/check_deployment.py https://ceystem.com

Ends with exit code 1 when something a visitor would run into is wrong.
"""
import json
import re
import sys
import urllib.error
import urllib.parse
import urllib.request

LOCAL = {'localhost', '127.0.0.1'}


class Stay(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args): return None


opener = urllib.request.build_opener(Stay)


def get(url):
    """(status, headers, text); status 0 when nothing answered."""
    try:
        r = opener.open(urllib.request.Request(url, headers={'User-Agent': 'deployment-check/1.0', 'Accept': '*/*'}), timeout=25)
    except urllib.error.HTTPError as e: r = e
    except (urllib.error.URLError, OSError) as e: return 0, {}, str(e)
    return r.status, r.headers, r.read().decode('utf-8', 'replace')


def parsed(text):
    try: return json.loads(text)
    except ValueError: return {}


def settings(text):
    """The values of /config.js."""
    return dict(re.findall(r'(keycloakUrl|keycloakRealm|keycloakClientId): "([^"]*)"', text))


def main():
    if len(sys.argv) != 2 or not sys.argv[1].startswith(('http://', 'https://')): sys.exit(__doc__)
    site = sys.argv[1].rstrip('/')
    public = urllib.parse.urlsplit(site).hostname not in LOCAL
    bad = []

    def check(ok, what, fix=''):
        print(('ok    ' if ok else 'WRONG ') + what + ('' if ok or not fix else f'\n      {fix}'))
        if not ok: bad.append(what)
        return ok

    check(not public or site.startswith('https://'), 'the website uses https')
    status, head, page = get(site + '/')
    if not check(status == 200 and '<div id="root">' in page, 'the website opens', page[:200] if not status else f'It answered {status}.'): sys.exit(1)
    check(head.get('Content-Security-Policy') and head.get('X-Content-Type-Options') == 'nosniff', 'the security headers are sent')
    check('silent-check-sso' in get(site + '/silent-check-sso.html')[2], 'the page that keeps people signed in is there')

    config = settings(get(site + '/config.js')[2])
    if check(len(config) == 3, 'the website knows its sign-in server', 'Set KC_HOSTNAME_URL, KEYCLOAK_REALM and KEYCLOAK_CLIENT_ID in .env, then docker compose up -d frontend.'):
        keycloak, realm = config['keycloakUrl'].rstrip('/'), config['keycloakRealm']
        base = f'{keycloak}/realms/{realm}'
        check(not public or (keycloak.startswith('https://') and urllib.parse.urlsplit(keycloak).hostname not in LOCAL), f'the sign-in server {keycloak} can be reached by visitors', 'KC_HOSTNAME_URL is a local address.')
        status, _, text = get(base + '/.well-known/openid-configuration')
        if check(status == 200, f'the sign-in server has the realm {realm}', f'It answered {status or text}.'):
            issuer = parsed(text).get('issuer')
            check(issuer == base, 'its tokens name the address the website uses', f'They name {issuer}; KC_HOSTNAME of Keycloak differs from KC_HOSTNAME_URL.')

            def login(back):
                return get(base + '/protocol/openid-connect/auth?' + urllib.parse.urlencode({'client_id': config['keycloakClientId'], 'redirect_uri': back, 'response_type': 'code', 'scope': 'openid',
                                                                                            'code_challenge': 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'code_challenge_method': 'S256'}))[0]
            check(login(site + '/ndi') == 200, 'people can sign in and come back', f'Run: python scripts/keycloak_client.py --site {site} --apply')
            check(login('https://example.invalid/') == 400, 'nobody is sent to a foreign address after signing in', f'Run: python scripts/keycloak_client.py --site {site} --apply')
        if public: check(get(keycloak + '/admin/master/console/')[0] in (401, 403, 404), 'the Keycloak administration is closed to the internet')

    status, _, text = get(site + '/api/ndi/health')
    check(status == 200 and parsed(text).get('ok') is True, 'the API, database, cache and storage work', f'/api/ndi/health answered {status}{': ' + text[:200] if parsed(text) else ''}. After an update: php artisan migrate --force, then ndi:setup.')
    check(get(site + '/api/ndi/me')[0] == 401, 'the API refuses a caller without a token')
    status, _, text = get(site + '/api/research-forms')
    check(status == 200, 'the research forms can be asked for', 'Check FORM_BUILDER_API_URL and FORM_BUILDER_API_KEY.')
    if status == 200 and not parsed(text).get('data'): print('note  no research forms are shown: none published, or FORM_BUILDER_API_URL / FORM_BUILDER_API_KEY are not set')

    print(f'\n{len(bad)} problem(s)' if bad else '\nEverything a visitor needs works.')
    sys.exit(1 if bad else 0)


if __name__ == '__main__':
    main()

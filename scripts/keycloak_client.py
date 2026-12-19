"""Sets which addresses may use the website's Keycloak client, and what its tokens need for the API.

    python scripts/keycloak_client.py --site https://ceystem.com            # shows what would change
    python scripts/keycloak_client.py --site https://ceystem.com --apply    # changes it

Run it on the machine that runs Keycloak: the administration API is not open to the internet. The given sites REPLACE the list,
so an address that is no longer ours (an old sharing link, for example) cannot receive anyone's sign-in. Users, roles, flows and
passwords are not touched. The client as it was is saved in .local/ first. Administrator name and password come from
KEYCLOAK_ADMIN and KEYCLOAK_ADMIN_PASSWORD, or from the running container.
"""
import argparse
import datetime
import json
import os
import pathlib
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

LOCAL = {'localhost', '127.0.0.1'}
MAPPER = 'oidc-audience-mapper'


def site(value):
    u = urllib.parse.urlsplit(value.rstrip('/'))
    if not u.hostname or u.path or u.query or u.fragment or '*' in value or u.username:
        raise argparse.ArgumentTypeError(f'{value}: give scheme and host only, without a wildcard')
    if u.scheme != 'https' and not (u.scheme == 'http' and u.hostname in LOCAL):
        raise argparse.ArgumentTypeError(f'{value}: only https, or http on localhost')
    return f'{u.scheme}://{u.netloc}'


def wanted(client, sites, audience):
    """The client with the right addresses and audience; everything else as it was."""
    new = json.loads(json.dumps(client))
    new['redirectUris'] = [s + '/*' for s in sites]
    new['webOrigins'] = list(sites)
    new['implicitFlowEnabled'] = False
    new.setdefault('attributes', {}).update({'pkce.code.challenge.method': 'S256', 'post.logout.redirect.uris': '+'})
    mappers = new.setdefault('protocolMappers', [])
    if not any(m.get('protocolMapper') == MAPPER and m.get('config', {}).get('included.custom.audience') == audience
               and m['config'].get('access.token.claim') == 'true' for m in mappers):
        mappers.append({'name': 'ceylonica-api-audience', 'protocol': 'openid-connect', 'protocolMapper': MAPPER, 'consentRequired': False,
                        'config': {'included.custom.audience': audience, 'id.token.claim': 'false', 'access.token.claim': 'true'}})
    return new


def differences(old, new):
    flat = lambda c: {'redirectUris': sorted(c.get('redirectUris') or []), 'webOrigins': sorted(c.get('webOrigins') or []), 'implicitFlowEnabled': bool(c.get('implicitFlowEnabled')),
                      'pkce': (c.get('attributes') or {}).get('pkce.code.challenge.method'), 'post logout': (c.get('attributes') or {}).get('post.logout.redirect.uris'),
                      'audiences': sorted(m['config'].get('included.custom.audience', '') for m in c.get('protocolMappers') or [] if m.get('protocolMapper') == MAPPER)}
    a, b = flat(old), flat(new)
    return [(k, a[k], b[k]) for k in a if a[k] != b[k]]


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument('--site', action='append', required=True, type=site, help='address of the website; repeat for more than one')
    p.add_argument('--keycloak', default='http://127.0.0.1:8081', help='Keycloak as reached from this machine')
    p.add_argument('--realm', default=os.environ.get('KEYCLOAK_REALM', 'celonica-admin'))
    p.add_argument('--client', default=os.environ.get('KEYCLOAK_CLIENT_ID', 'celonica-frontend'))
    p.add_argument('--audience', default=os.environ.get('KEYCLOAK_API_AUDIENCE', 'ceylonica-api'))
    p.add_argument('--container', default='celonica-web-keycloak')
    p.add_argument('--apply', action='store_true')
    a = p.parse_args()

    env = dict(os.environ)
    if not env.get('KEYCLOAK_ADMIN_PASSWORD'):
        found = subprocess.run(['docker', 'inspect', a.container], capture_output=True, text=True)
        if found.returncode: sys.exit('Set KEYCLOAK_ADMIN and KEYCLOAK_ADMIN_PASSWORD: the Keycloak container was not found.')
        box = dict(v.split('=', 1) for v in json.loads(found.stdout)[0]['Config']['Env'] if '=' in v)
        env.update(KEYCLOAK_ADMIN=box.get('KC_BOOTSTRAP_ADMIN_USERNAME', 'admin'), KEYCLOAK_ADMIN_PASSWORD=box.get('KC_BOOTSTRAP_ADMIN_PASSWORD', ''))

    def call(path, method='GET', data=None, headers=None):
        request = urllib.request.Request(a.keycloak.rstrip('/') + path, method=method, data=data, headers=headers or {})
        with urllib.request.urlopen(request, timeout=20) as r:
            body = r.read()
            return json.loads(body) if body else None

    try:
        token = call('/realms/master/protocol/openid-connect/token', 'POST', urllib.parse.urlencode({
            'client_id': 'admin-cli', 'grant_type': 'password', 'username': env.get('KEYCLOAK_ADMIN', 'admin'), 'password': env['KEYCLOAK_ADMIN_PASSWORD']}).encode())['access_token']
        head = {'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json'}
        base = f'/admin/realms/{urllib.parse.quote(a.realm)}/clients'
        clients = call(f'{base}?clientId={urllib.parse.quote(a.client)}', headers=head)
    except urllib.error.HTTPError as e:
        sys.exit(f'Keycloak refused ({e.code}). Check the administrator password and the realm "{a.realm}".')
    except urllib.error.URLError as e:
        sys.exit(f'Keycloak cannot be reached at {a.keycloak}: {e.reason}')
    if not clients: sys.exit(f'The realm "{a.realm}" has no client "{a.client}".')

    old = clients[0]
    new = wanted(old, list(dict.fromkeys(a.site)), a.audience)
    if old.get('directAccessGrantsEnabled'):
        print('Note: direct password sign-in is on for this client. It skips the SMS step; turn it off on a public server unless something needs it.')
    changes = differences(old, new)
    if not changes: return print('Nothing to change.')
    for name, before, after in changes: print(f'{name}\n  now:  {before}\n  then: {after}')
    if not a.apply: return print('Nothing was changed. Add --apply to change it.')

    folder = pathlib.Path(__file__).resolve().parents[1] / '.local'
    folder.mkdir(exist_ok=True)
    backup = folder / f'keycloak-client-{a.client}-{datetime.datetime.now():%Y%m%d-%H%M%S}.json'
    backup.write_text(json.dumps(old, indent=2), encoding='utf-8')
    call(f"{base}/{old['id']}", 'PUT', json.dumps(new).encode(), head)
    # A client update leaves protocol mappers alone, so a missing one is added by itself.
    known = {m.get('id') for m in old.get('protocolMappers') or []}
    for m in new['protocolMappers']:
        if m.get('id') not in known or 'id' not in m: call(f"{base}/{old['id']}/protocol-mappers/models", 'POST', json.dumps(m).encode(), head)
    left = differences(call(f"{base}/{old['id']}", headers=head), new)
    if left: sys.exit(f'Keycloak did not take every change: {left}. The client as it was: {backup}')
    print(f'Done. The client as it was: {backup}')


if __name__ == '__main__':
    main()

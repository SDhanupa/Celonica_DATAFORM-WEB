import Keycloak from 'keycloak-js';
import { pack, unpack } from './returnAddress';

declare global {
  interface Window { __CEYSTEM_CONFIG__?: { keycloakUrl?: string; keycloakRealm?: string; keycloakClientId?: string } }
}

// /config.js is written when the web container starts (frontend/docker/runtime-config.sh), so one image works at any address.
// Without it, as with `npm run dev`, the values from the .env files apply.
const config = window.__CEYSTEM_CONFIG__ ?? {};

const keycloak = new Keycloak({
  url: config.keycloakUrl || import.meta.env.VITE_KEYCLOAK_URL,
  realm: config.keycloakRealm || import.meta.env.VITE_KEYCLOAK_REALM,
  clientId: config.keycloakClientId || import.meta.env.VITE_KEYCLOAK_CLIENT_ID,
});

// Every sign-in and registration builds its address here. Coming back, the query is restored before the router reads it.
const createLoginUrl = keycloak.createLoginUrl.bind(keycloak);
keycloak.createLoginUrl = options => createLoginUrl({ ...options, redirectUri: pack(options?.redirectUri ?? window.location.href, window.location.href) });
const returned = unpack(window.location.href);
if (returned) window.history.replaceState(window.history.state, '', returned);

export default keycloak;

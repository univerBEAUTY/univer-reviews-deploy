/**
 * "Entrar com o univerhub" (OpenID Connect).
 *
 * Return URL to register in the hub: <admin URL>/api/auth/oauth2/callback/univerhub
 *
 * The hub signs in people who ALREADY have an account here: it never creates
 * one (a new user would get a workspace of their own). The first time, the
 * account is found by the e-mail, and only when the hub says it was confirmed
 * there; from then on, by the hub's own id for the person (`sub`).
 *
 * Without UNIVERHUB_CLIENT_ID and UNIVERHUB_CLIENT_SECRET it is off: the button
 * answers that it could not sign in and nothing else changes.
 */
import { genericOAuth } from 'better-auth/plugins'

const issuer = (process.env.UNIVERHUB_ISSUER || 'https://accounts.univer.beauty').replace(/\/$/, '')
const clientId = process.env.UNIVERHUB_CLIENT_ID || ''
const clientSecret = process.env.UNIVERHUB_CLIENT_SECRET || ''

const enabled = clientId !== '' && clientSecret !== ''

export const univerhubLogin = () =>
  genericOAuth({
    config: enabled
      ? [
          {
            providerId: 'univerhub',
            discoveryUrl: `${issuer}/.well-known/openid-configuration`,
            clientId,
            clientSecret,
            scopes: ['openid', 'profile', 'email'],
            pkce: true,
            authentication: 'basic',
            disableSignUp: true,
            mapProfileToUser: (profile) => ({
              emailVerified: profile.email_verified === true,
              name: profile.name || profile.email,
            }),
          },
        ]
      : [],
  })

/**
 * Native browser WebAuthn / Passkeys helper (zero external dependencies).
 */

export interface SerializedPasskeyRegistration {
  id: string
  rawId: string
  type: string
  response: {
    clientDataJSON: string
    attestationObject: string
    transports?: string[]
  }
}

export interface SerializedPasskeyAssertion {
  id: string
  rawId: string
  type: string
  response: {
    clientDataJSON: string
    authenticatorData: string
    signature: string
    userHandle?: string | null
  }
}

export function isWebAuthnSupported(): boolean {
  return (
    typeof window !== 'undefined'
    && typeof window.PublicKeyCredential !== 'undefined'
    && typeof navigator !== 'undefined'
    && typeof navigator.credentials !== 'undefined'
    && typeof navigator.credentials.create === 'function'
    && typeof navigator.credentials.get === 'function'
  )
}

export function base64UrlToUint8Array(base64url: string): Uint8Array<ArrayBuffer> {
  const padded = base64url
    .replace(/-/g, '+')
    .replace(/_/g, '/')
    .padEnd(Math.ceil(base64url.length / 4) * 4, '=')
  const binary = window.atob(padded)
  const buffer = new ArrayBuffer(binary.length)
  const bytes = new Uint8Array(buffer)
  for (let i = 0; i < binary.length; i += 1) {
    bytes[i] = binary.charCodeAt(i)
  }
  return bytes
}

export function bufferToBase64Url(input: ArrayBuffer | Uint8Array): string {
  const bytes = input instanceof Uint8Array ? input : new Uint8Array(input)
  let binary = ''
  for (let i = 0; i < bytes.byteLength; i += 1) {
    binary += String.fromCharCode(bytes[i])
  }
  return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function mapDescriptors(
  list: unknown,
): PublicKeyCredentialDescriptor[] | undefined {
  if (!Array.isArray(list)) return undefined

  return list.map((item) => {
    const entry = item as { type: PublicKeyCredentialType; id: string; transports?: AuthenticatorTransport[] }
    const mapped: PublicKeyCredentialDescriptor = {
      type: entry.type || 'public-key',
      id: base64UrlToUint8Array(entry.id),
    }
    if (Array.isArray(entry.transports) && entry.transports.length > 0) {
      mapped.transports = entry.transports
    }
    return mapped
  })
}

export async function createPasskeyCredential(
  rawOptions: Record<string, unknown>,
): Promise<SerializedPasskeyRegistration> {
  const user = rawOptions.user as { id: string; name: string; displayName: string }
  const publicKey: PublicKeyCredentialCreationOptions = {
    ...(rawOptions as unknown as PublicKeyCredentialCreationOptions),
    challenge: base64UrlToUint8Array(String(rawOptions.challenge)),
    user: {
      ...user,
      id: base64UrlToUint8Array(user.id),
    },
    excludeCredentials: mapDescriptors(rawOptions.excludeCredentials),
  }

  const credential = await navigator.credentials.create({ publicKey })
  if (!(credential instanceof PublicKeyCredential)) {
    throw new Error('Passkey registration was cancelled.')
  }

  const response = credential.response as AuthenticatorAttestationResponse
  const transports =
    typeof response.getTransports === 'function' ? response.getTransports() : undefined

  return {
    id: bufferToBase64Url(credential.rawId),
    rawId: bufferToBase64Url(credential.rawId),
    type: credential.type,
    response: {
      clientDataJSON: bufferToBase64Url(response.clientDataJSON),
      attestationObject: bufferToBase64Url(response.attestationObject),
      ...(transports && transports.length > 0 ? { transports } : {}),
    },
  }
}

export async function getPasskeyAssertion(
  rawOptions: Record<string, unknown>,
): Promise<SerializedPasskeyAssertion> {
  const publicKey: PublicKeyCredentialRequestOptions = {
    ...(rawOptions as unknown as PublicKeyCredentialRequestOptions),
    challenge: base64UrlToUint8Array(String(rawOptions.challenge)),
    allowCredentials: mapDescriptors(rawOptions.allowCredentials),
  }

  const credential = await navigator.credentials.get({ publicKey })
  if (!(credential instanceof PublicKeyCredential)) {
    throw new Error('Passkey authentication was cancelled.')
  }

  const response = credential.response as AuthenticatorAssertionResponse

  return {
    id: bufferToBase64Url(credential.rawId),
    rawId: bufferToBase64Url(credential.rawId),
    type: credential.type,
    response: {
      clientDataJSON: bufferToBase64Url(response.clientDataJSON),
      authenticatorData: bufferToBase64Url(response.authenticatorData),
      signature: bufferToBase64Url(response.signature),
      userHandle: response.userHandle ? bufferToBase64Url(response.userHandle) : null,
    },
  }
}

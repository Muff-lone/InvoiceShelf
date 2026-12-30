import { client } from '../client'
import { API } from '../endpoints'
import type { User } from '@/scripts/types/domain/user'
import type { ApiResponse } from '@/scripts/types/api'
import type {
  SerializedPasskeyAssertion,
  SerializedPasskeyRegistration,
} from '@/scripts/utils/webauthn'

export interface LoginPayload {
  email: string
  password: string
  remember?: boolean
}

export interface MfaChallengeMethods {
  totp: boolean
  recovery_code: boolean
  passkey: boolean
}

export interface MfaChallengeResponse {
  two_factor_required: true
  challenge_token: string
  methods: MfaChallengeMethods
}

export interface LoginResponse {
  token?: string
  user?: User
  two_factor_required?: boolean
  challenge_token?: string
  methods?: MfaChallengeMethods
}

/**
 * Bearer sign-in. `username` is the account's email address; `device_name`
 * names the token so a lost device can be cut off from another session.
 */
export interface TokenLoginPayload {
  username: string
  password: string
  device_name: string
}

export interface TokenLoginResponse {
  type?: string
  token?: string
  two_factor_required?: boolean
  challenge_token?: string
  methods?: MfaChallengeMethods
}

export interface WebAuthnPasskey {
  id: number
  name: string
  aaguid: string | null
  transports: string[]
  last_used_at: string | null
  created_at: string | null
}

export interface MfaStatusResponse {
  mfa_enabled: boolean
  totp_enabled: boolean
  totp_confirmed_at: string | null
  recovery_codes_remaining: number
  passkeys: WebAuthnPasskey[]
}

export interface MfaTotpSetupResponse {
  secret: string
  otpauth_uri: string
  qr_code_data_uri: string
}

export interface PasskeyAssertionOptionsResponse {
  passkey_login_token?: string
  publicKey: Record<string, unknown>
}

export interface PasskeyRegistrationOptionsResponse {
  registration_token: string
  publicKey: Record<string, unknown>
}

export interface ForgotPasswordPayload {
  email: string
}

export interface ResetPasswordPayload {
  email: string
  password: string
  password_confirmation: string
  token: string
}

export interface InvitationDetails {
  email: string
  company_name: string
  invited_by: string
}

export interface RegisterWithInvitationPayload {
  name: string
  email: string
  password: string
  password_confirmation: string
  invitation_token: string
}

export interface RegisterWithInvitationResponse {
  type: string
  token: string
}

export const authService = {
  async refreshCsrfCookie(): Promise<void> {
    await client.get(API.CSRF_COOKIE)
  },

  async login(payload: LoginPayload): Promise<LoginResponse> {
    await client.get(API.CSRF_COOKIE)
    const { data } = await client.post<LoginResponse>(API.LOGIN, payload)
    return data
  },

  async verifyMfa(payload: {
    challenge_token: string
    code?: string
    credential?: SerializedPasskeyAssertion
  }): Promise<void> {
    await client.post(API.LOGIN_MFA_VERIFY, payload)
  },

  async getPasskeyLoginOptions(challengeToken?: string): Promise<PasskeyAssertionOptionsResponse> {
    await client.get(API.CSRF_COOKIE)
    const { data } = await client.post<PasskeyAssertionOptionsResponse>(
      API.LOGIN_MFA_PASSKEY_OPTIONS,
      challengeToken ? { challenge_token: challengeToken } : {},
    )
    return data
  },

  async loginWithPasskey(payload: {
    passkey_login_token: string
    credential: SerializedPasskeyAssertion
    remember?: boolean
  }): Promise<void> {
    await client.post(API.LOGIN_MFA_PASSKEY_LOGIN, payload)
  },

  async logout(): Promise<void> {
    await client.post(API.LOGOUT)
  },

  /**
   * Sign in for a client that has no cookie jar to put a session in.
   */
  async loginWithToken(payload: TokenLoginPayload): Promise<TokenLoginResponse> {
    const { data } = await client.post<TokenLoginResponse>(API.TOKEN_LOGIN, payload)
    return data
  },

  async verifyMfaWithToken(payload: {
    challenge_token: string
    code?: string
    credential?: SerializedPasskeyAssertion
  }): Promise<TokenLoginResponse> {
    const { data } = await client.post<TokenLoginResponse>(API.TOKEN_MFA_VERIFY, payload)
    return data
  },

  async getPasskeyTokenOptions(challengeToken?: string): Promise<PasskeyAssertionOptionsResponse> {
    const { data } = await client.post<PasskeyAssertionOptionsResponse>(
      API.TOKEN_MFA_PASSKEY_OPTIONS,
      challengeToken ? { challenge_token: challengeToken } : {},
    )
    return data
  },

  async loginWithPasskeyToken(payload: {
    passkey_login_token: string
    credential: SerializedPasskeyAssertion
    device_name?: string
  }): Promise<TokenLoginResponse> {
    const { data } = await client.post<TokenLoginResponse>(API.TOKEN_MFA_PASSKEY_LOGIN, payload)
    return data
  },

  /**
   * Revoke the token that carries this request, and only that one, so the
   * account's other devices stay signed in.
   */
  async logoutWithToken(): Promise<void> {
    await client.post(API.TOKEN_LOGOUT)
  },

  // Authenticated MFA management
  async getMfaStatus(): Promise<MfaStatusResponse> {
    const { data } = await client.get<MfaStatusResponse>(`${API.AUTH_MFA}/status`)
    return data
  },

  async setupTotp(password: string): Promise<MfaTotpSetupResponse> {
    const { data } = await client.post<MfaTotpSetupResponse>(`${API.AUTH_MFA}/totp/setup`, {
      password,
    })
    return data
  },

  async confirmTotp(code: string): Promise<{ totp_enabled: boolean; recovery_codes: string[] }> {
    const { data } = await client.post<{ totp_enabled: boolean; recovery_codes: string[] }>(
      `${API.AUTH_MFA}/totp/confirm`,
      { code },
    )
    return data
  },

  async disableTotp(password: string): Promise<{ totp_enabled: boolean; mfa_enabled: boolean }> {
    const { data } = await client.post<{ totp_enabled: boolean; mfa_enabled: boolean }>(
      `${API.AUTH_MFA}/totp/disable`,
      { password },
    )
    return data
  },

  async regenerateRecoveryCodes(password: string): Promise<{ recovery_codes: string[] }> {
    const { data } = await client.post<{ recovery_codes: string[] }>(
      `${API.AUTH_MFA}/recovery-codes/regenerate`,
      { password },
    )
    return data
  },

  async getPasskeyRegistrationOptions(password: string): Promise<PasskeyRegistrationOptionsResponse> {
    const { data } = await client.post<PasskeyRegistrationOptionsResponse>(
      `${API.AUTH_MFA}/passkeys/options`,
      { password },
    )
    return data
  },

  async registerPasskey(payload: {
    registration_token: string
    name: string
    credential: SerializedPasskeyRegistration
  }): Promise<{ passkey: WebAuthnPasskey; recovery_codes: string[] | null }> {
    const { data } = await client.post<{
      passkey: WebAuthnPasskey
      recovery_codes: string[] | null
    }>(`${API.AUTH_MFA}/passkeys`, payload)
    return data
  },

  async deletePasskey(id: number, password: string): Promise<{ success: boolean }> {
    const { data } = await client.delete<{ success: boolean }>(
      `${API.AUTH_MFA}/passkeys/${id}`,
      { data: { password } },
    )
    return data
  },

  async forgotPassword(payload: ForgotPasswordPayload): Promise<ApiResponse<{ success: boolean }>> {
    const { data } = await client.post(API.FORGOT_PASSWORD, payload)
    return data
  },

  async resetPassword(payload: ResetPasswordPayload): Promise<ApiResponse<{ success: boolean }>> {
    const { data } = await client.post(API.RESET_PASSWORD, payload)
    return data
  },

  async check(): Promise<ApiResponse<{ success: boolean }>> {
    const { data } = await client.get(API.AUTH_CHECK)
    return data
  },

  async getInvitationDetails(token: string): Promise<ApiResponse<InvitationDetails>> {
    const { data } = await client.get(`${API.INVITATION_DETAILS}/${token}/details`)
    return data
  },

  async registerWithInvitation(payload: RegisterWithInvitationPayload): Promise<RegisterWithInvitationResponse> {
    const { data } = await client.post<RegisterWithInvitationResponse>(API.REGISTER_WITH_INVITATION, payload)
    return data
  },
}

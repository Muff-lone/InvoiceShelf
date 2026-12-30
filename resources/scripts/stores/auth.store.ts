import { defineStore } from 'pinia'
import { ref } from 'vue'
import { authService } from '@/scripts/api/services/auth.service'
import type {
  ForgotPasswordPayload,
  LoginPayload,
  MfaChallengeResponse,
  ResetPasswordPayload,
} from '@/scripts/api/services/auth.service'
import { useNotificationStore } from './notification.store'
import { handleApiError } from '../utils/error-handling'
import * as localStore from '../utils/local-storage'
import { getPasskeyAssertion } from '../utils/webauthn'
import { platform } from '../platform'
import { LS_KEYS } from '../config/constants'

export interface LoginData {
  email: string
  password: string
  remember: boolean
}

export interface LoginResult {
  twoFactorRequired: boolean
  challenge?: MfaChallengeResponse
}

export interface ForgotPasswordData {
  email: string
}

export interface ResetPasswordData {
  email: string
  password: string
  password_confirmation: string
  token: string
}

export const useAuthStore = defineStore('auth', () => {
  // State
  const loginData = ref<LoginData>({
    email: '',
    password: '',
    remember: false,
  })

  const forgotPasswordData = ref<ForgotPasswordData>({
    email: '',
  })

  const resetPasswordData = ref<ResetPasswordData>({
    email: '',
    password: '',
    password_confirmation: '',
    token: '',
  })

  function clearLoginCredentialsSoon(): void {
    setTimeout(() => {
      loginData.value.email = ''
      loginData.value.password = ''
    }, 1000)
  }

  // Actions
  async function login(data: LoginPayload): Promise<LoginResult> {
    try {
      if (__INVOICESHELF_CLIENT__) {
        // No cookie jar and no CSRF round trip in a client: trade the
        // credentials for a token named after the device holding it.
        const response = await authService.loginWithToken({
          username: data.email,
          password: data.password,
          device_name: await platform.deviceName(),
        })

        if (response.two_factor_required && response.challenge_token && response.methods) {
          return {
            twoFactorRequired: true,
            challenge: {
              two_factor_required: true,
              challenge_token: response.challenge_token,
              methods: response.methods,
            },
          }
        }

        // Stored with the scheme, because that is what the request
        // interceptor puts in the Authorization header verbatim.
        if (response.token) {
          localStore.set(LS_KEYS.AUTH_TOKEN, `Bearer ${response.token}`)
        }
      } else {
        const response = await authService.login(data)

        if (response?.two_factor_required && response.challenge_token && response.methods) {
          return {
            twoFactorRequired: true,
            challenge: {
              two_factor_required: true,
              challenge_token: response.challenge_token,
              methods: response.methods,
            },
          }
        }
      }

      clearLoginCredentialsSoon()
      return { twoFactorRequired: false }
    } catch (err: unknown) {
      handleApiError(err)
      throw err
    }
  }

  async function verifyMfaCode(challengeToken: string, code: string): Promise<void> {
    try {
      if (__INVOICESHELF_CLIENT__) {
        const response = await authService.verifyMfaWithToken({
          challenge_token: challengeToken,
          code,
        })
        if (response.token) {
          localStore.set(LS_KEYS.AUTH_TOKEN, `Bearer ${response.token}`)
        }
      } else {
        await authService.verifyMfa({
          challenge_token: challengeToken,
          code,
        })
      }

      clearLoginCredentialsSoon()
    } catch (err: unknown) {
      handleApiError(err)
      throw err
    }
  }

  async function verifyMfaPasskey(challengeToken: string): Promise<void> {
    try {
      if (__INVOICESHELF_CLIENT__) {
        const options = await authService.getPasskeyTokenOptions(challengeToken)
        const credential = await getPasskeyAssertion(options.publicKey)
        const response = await authService.verifyMfaWithToken({
          challenge_token: challengeToken,
          credential,
        })
        if (response.token) {
          localStore.set(LS_KEYS.AUTH_TOKEN, `Bearer ${response.token}`)
        }
      } else {
        const options = await authService.getPasskeyLoginOptions(challengeToken)
        const credential = await getPasskeyAssertion(options.publicKey)
        await authService.verifyMfa({
          challenge_token: challengeToken,
          credential,
        })
      }

      clearLoginCredentialsSoon()
    } catch (err: unknown) {
      handleApiError(err)
      throw err
    }
  }

  async function loginWithPasskey(): Promise<void> {
    try {
      if (__INVOICESHELF_CLIENT__) {
        const options = await authService.getPasskeyTokenOptions()
        const credential = await getPasskeyAssertion(options.publicKey)
        const response = await authService.loginWithPasskeyToken({
          passkey_login_token: options.passkey_login_token ?? '',
          credential,
          device_name: await platform.deviceName(),
        })
        if (response.token) {
          localStore.set(LS_KEYS.AUTH_TOKEN, `Bearer ${response.token}`)
        }
      } else {
        const options = await authService.getPasskeyLoginOptions()
        const credential = await getPasskeyAssertion(options.publicKey)
        await authService.loginWithPasskey({
          passkey_login_token: options.passkey_login_token ?? '',
          credential,
        })
      }

      clearLoginCredentialsSoon()
    } catch (err: unknown) {
      handleApiError(err)
      throw err
    }
  }

  async function logout(): Promise<void> {
    const notificationStore = useNotificationStore()

    try {
      if (__INVOICESHELF_CLIENT__) {
        await authService.logoutWithToken()
      } else {
        await authService.logout()
      }

      notificationStore.showNotification({
        type: 'success',
        message: 'Logged out successfully.',
      })

      localStore.remove('auth.token')
      localStore.remove('selectedCompany')

      // There is no session to re-arm a CSRF token for in a client.
      if (!__INVOICESHELF_CLIENT__) {
        await authService.refreshCsrfCookie().catch(() => {})
      }
    } catch (err: unknown) {
      handleApiError(err)
      localStore.remove('auth.token')
      localStore.remove('selectedCompany')

      if (!__INVOICESHELF_CLIENT__) {
        await authService.refreshCsrfCookie().catch(() => {})
      }

      throw err
    }
  }

  async function forgotPassword(data: ForgotPasswordPayload): Promise<void> {
    try {
      await authService.forgotPassword(data)
    } catch (err: unknown) {
      handleApiError(err)
      throw err
    }
  }

  async function resetPassword(data: ResetPasswordPayload): Promise<void> {
    try {
      await authService.resetPassword(data)
    } catch (err: unknown) {
      handleApiError(err)
      throw err
    }
  }

  return {
    loginData,
    forgotPasswordData,
    resetPasswordData,
    login,
    verifyMfaCode,
    verifyMfaPasskey,
    loginWithPasskey,
    logout,
    forgotPassword,
    resetPassword,
  }
})

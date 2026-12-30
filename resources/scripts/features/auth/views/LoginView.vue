<template>
  <form
    v-if="!mfaChallenge"
    id="loginForm"
    class="mt-12 text-start"
    @submit.prevent="onSubmit"
  >
    <BaseInputGroup
      :error="v$.email.$error && v$.email.$errors[0].$message"
      :label="$t('login.email')"
      class="mb-4"
      required
    >
      <BaseInput
        v-model="authStore.loginData.email"
        autocomplete="username"
        :invalid="v$.email.$error"
        focus
        type="email"
        name="email"
        @input="v$.email.$touch()"
      />
    </BaseInputGroup>

    <BaseInputGroup
      :error="v$.password.$error && v$.password.$errors[0].$message"
      :label="$t('login.password')"
      class="mb-4"
      required
    >
      <BaseInput
        v-model="authStore.loginData.password"
        autocomplete="current-password"
        :invalid="v$.password.$error"
        type="password"
        revealable
        name="password"
        @input="v$.password.$touch()"
      />
    </BaseInputGroup>

    <div class="mt-5 mb-8">
      <div class="mb-4">
        <router-link
          to="forgot-password"
          class="text-sm text-primary-600 hover:text-body"
        >
          {{ $t('login.forgot_password') }}
        </router-link>
      </div>
    </div>

    <BaseButton :loading="isLoading" type="submit" class="w-full justify-center">
      {{ $t('login.login') }}
    </BaseButton>

    <BaseButton
      v-if="webAuthnSupported"
      type="button"
      variant="primary-outline"
      class="w-full justify-center mt-3"
      :loading="isPasskeyLoading"
      :disabled="isLoading || isPasskeyLoading"
      @click="onPasswordlessPasskey"
    >
      <template #left="slotProps">
        <BaseIcon v-if="!isPasskeyLoading" name="KeyIcon" :class="slotProps.class" />
      </template>
      {{ $t('mfa.sign_in_with_passkey') }}
    </BaseButton>

    <div
      v-if="demo"
      role="note"
      class="p-4 mt-8 text-sm border rounded-lg border-line-default bg-surface-secondary text-body"
    >
      <p class="font-medium text-heading">{{ $t('demo.login_title') }}</p>
      <p class="mt-1">{{ $t('demo.login_note', { email: demo.email, password: demo.password }) }}</p>
      <template v-if="demo.portal_path">
        <a :href="demo.portal_path" class="inline-flex mt-3 font-medium text-primary-600 hover:underline">
          {{ $t('demo.try_portal') }}
        </a>
        <p class="mt-1 text-muted">
          {{ $t('demo.portal_note', { email: demo.portal_email, password: demo.portal_password }) }}
        </p>
      </template>
    </div>
  </form>

  <form
    v-else
    id="mfaChallengeForm"
    class="mt-12 text-start space-y-5"
    @submit.prevent="onSubmitMfaCode"
  >
    <div>
      <h2 class="text-lg font-semibold text-heading">
        {{ $t('mfa.challenge_title') }}
      </h2>
      <p class="mt-1 text-sm text-muted">
        {{ mfaMode === 'recovery' ? $t('mfa.challenge_recovery_help') : $t('mfa.challenge_totp_help') }}
      </p>
    </div>

    <BaseButton
      v-if="mfaChallenge.methods.passkey && webAuthnSupported"
      type="button"
      variant="primary-outline"
      class="w-full justify-center"
      :loading="isPasskeyLoading"
      :disabled="isLoading || isPasskeyLoading"
      @click="onVerifyMfaPasskey"
    >
      <template #left="slotProps">
        <BaseIcon v-if="!isPasskeyLoading" name="KeyIcon" :class="slotProps.class" />
      </template>
      {{ $t('mfa.use_passkey') }}
    </BaseButton>

    <div class="space-y-4">
      <BaseInputGroup
        :label="mfaMode === 'recovery' ? $t('mfa.recovery_or_emergency_label') : $t('mfa.totp_code_label')"
        required
      >
        <BaseInput
          v-model="mfaCode"
          :autocomplete="mfaMode === 'recovery' ? 'off' : 'one-time-code'"
          :inputmode="mfaMode === 'recovery' ? 'text' : 'numeric'"
          :placeholder="mfaMode === 'recovery' ? 'XXXX-XXXX' : '123456'"
          focus
          name="mfa_code"
        />
      </BaseInputGroup>

      <BaseButton
        :loading="isLoading"
        :disabled="isLoading || !mfaCode.trim()"
        type="submit"
        class="w-full justify-center"
      >
        {{ $t('mfa.verify_and_login') }}
      </BaseButton>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2 pt-2 text-sm">
      <button
        type="button"
        class="text-primary-600 hover:text-body"
        @click="toggleMfaMode"
      >
        {{ mfaMode === 'recovery' ? $t('mfa.switch_to_totp') : $t('mfa.switch_to_recovery') }}
      </button>

      <button
        type="button"
        class="text-muted hover:text-heading"
        @click="cancelMfa"
      >
        {{ $t('mfa.back_to_login') }}
      </button>
    </div>
  </form>
</template>

<script setup lang="ts">
import { demoState } from '@/scripts/utils/demo'
import { isWebAuthnSupported } from '@/scripts/utils/webauthn'
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { required, email, helpers } from '@vuelidate/validators'
import { useVuelidate } from '@vuelidate/core'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../../../stores/auth.store'
import { useNotificationStore } from '../../../stores/notification.store'
import type { MfaChallengeResponse } from '@/scripts/api/services/auth.service'

declare global {
  interface Window {
    demo_mode?: boolean
  }
}

const notificationStore = useNotificationStore()
const authStore = useAuthStore()
const { t } = useI18n()
const router = useRouter()
const route = useRoute()

const isLoading = ref<boolean>(false)
const isPasskeyLoading = ref<boolean>(false)
const mfaChallenge = ref<MfaChallengeResponse | null>(null)
const mfaMode = ref<'totp' | 'recovery'>('totp')
const mfaCode = ref<string>('')
const webAuthnSupported = computed<boolean>(() => isWebAuthnSupported())

// Server-rendered pages a sign-in may return to. Keep in step with
// PostLoginRedirect::SERVER_PATHS (app/Domains/Accounts/Application).
const SERVER_REDIRECT_PATHS = ['/oauth/authorize']

function isServerRedirectPath(path: string): boolean {
  if (path.includes('\\')) {
    return false
  }

  return SERVER_REDIRECT_PATHS.some(
    (prefix) => path === prefix || path.startsWith(`${prefix}?`)
  )
}

const rules = {
  email: {
    required: helpers.withMessage(t('validation.required'), required),
    email: helpers.withMessage(t('validation.email_incorrect'), email),
  },
  password: {
    required: helpers.withMessage(t('validation.required'), required),
  },
}

const v$ = useVuelidate(
  rules,
  computed(() => authStore.loginData)
)

function finishLogin(): void {
  const nextRaw = typeof route.query.next === 'string' ? route.query.next : ''
  const safeNext =
    nextRaw.startsWith('/') && !nextRaw.startsWith('//')
      ? nextRaw
      : '/admin/dashboard'

  if (isServerRedirectPath(safeNext)) {
    window.location.assign(safeNext)
    return
  }

  router.push(safeNext)

  notificationStore.showNotification({
    type: 'success',
    message: t('general.login_successfully'),
  })
}

async function showAuthError(err: unknown): Promise<void> {
  const { handleApiError, getErrorTranslationKey } = await import('../../../utils/error-handling')
  const normalized = handleApiError(err)
  const key = getErrorTranslationKey(normalized.message)
  notificationStore.showNotification({
    type: 'error',
    message: key ? t(key) : normalized.message,
  })
}

async function onSubmit(): Promise<void> {
  v$.value.$touch()

  if (v$.value.$invalid) {
    return
  }

  isLoading.value = true

  try {
    const result = await authStore.login(authStore.loginData)

    if (result.twoFactorRequired && result.challenge) {
      mfaChallenge.value = result.challenge
      mfaMode.value = result.challenge.methods.totp ? 'totp' : 'recovery'
      mfaCode.value = ''
      isLoading.value = false
      return
    }

    finishLogin()
  } catch (err: unknown) {
    await showAuthError(err)
    isLoading.value = false
  }
}

async function onSubmitMfaCode(): Promise<void> {
  if (!mfaChallenge.value || !mfaCode.value.trim()) return

  isLoading.value = true
  try {
    await authStore.verifyMfaCode(mfaChallenge.value.challenge_token, mfaCode.value.trim())
    finishLogin()
  } catch (err: unknown) {
    await showAuthError(err)
    isLoading.value = false
  }
}

async function onVerifyMfaPasskey(): Promise<void> {
  if (!mfaChallenge.value) return

  isPasskeyLoading.value = true
  try {
    await authStore.verifyMfaPasskey(mfaChallenge.value.challenge_token)
    finishLogin()
  } catch (err: unknown) {
    await showAuthError(err)
    isPasskeyLoading.value = false
  }
}

async function onPasswordlessPasskey(): Promise<void> {
  isPasskeyLoading.value = true
  try {
    await authStore.loginWithPasskey()
    finishLogin()
  } catch (err: unknown) {
    await showAuthError(err)
    isPasskeyLoading.value = false
  }
}

function toggleMfaMode(): void {
  mfaMode.value = mfaMode.value === 'recovery' ? 'totp' : 'recovery'
  mfaCode.value = ''
}

function cancelMfa(): void {
  mfaChallenge.value = null
  mfaCode.value = ''
  mfaMode.value = 'totp'
}

const demo = demoState()

onMounted(() => {
  if (demo) {
    authStore.loginData.email = demo.email
    authStore.loginData.password = demo.password
  }
})
</script>

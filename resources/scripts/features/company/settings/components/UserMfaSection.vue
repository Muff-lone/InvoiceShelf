<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  authService,
  type MfaStatusResponse,
  type MfaTotpSetupResponse,
} from '@/scripts/api/services/auth.service'
import { useNotificationStore } from '@/scripts/stores/notification.store'
import { getErrorTranslationKey, handleApiError } from '@/scripts/utils/error-handling'
import { createPasskeyCredential, isWebAuthnSupported } from '@/scripts/utils/webauthn'

const { t } = useI18n()
const notificationStore = useNotificationStore()

const isLoading = ref<boolean>(true)
const isBusy = ref<boolean>(false)
const status = ref<MfaStatusResponse | null>(null)
const webAuthnSupported = computed<boolean>(() => isWebAuthnSupported())

// TOTP setup & management state
const totpSetup = ref<MfaTotpSetupResponse | null>(null)
const totpPassword = ref<string>('')
const totpConfirmCode = ref<string>('')
const disableTotpPassword = ref<string>('')
const showDisableTotpForm = ref<boolean>(false)

// Recovery codes state
const recoveryCodes = ref<string[]>([])
const regenPassword = ref<string>('')
const showRegenForm = ref<boolean>(false)

// Passkey registration & deletion state
const passkeyName = ref<string>('')
const passkeyPassword = ref<string>('')
const deletingPasskeyId = ref<number | null>(null)
const deletePasskeyPassword = ref<string>('')

async function notifyError(err: unknown): Promise<void> {
  const normalized = handleApiError(err)
  const key = getErrorTranslationKey(normalized.message)
  notificationStore.showNotification({
    type: 'error',
    message: key ? t(key) : normalized.message,
  })
}

async function fetchStatus(): Promise<void> {
  isLoading.value = true
  try {
    status.value = await authService.getMfaStatus()
  } catch (err) {
    await notifyError(err)
  } finally {
    isLoading.value = false
  }
}

async function startTotpSetup(): Promise<void> {
  if (!totpPassword.value) return
  isBusy.value = true
  try {
    totpSetup.value = await authService.setupTotp(totpPassword.value)
    totpPassword.value = ''
    totpConfirmCode.value = ''
  } catch (err) {
    await notifyError(err)
  } finally {
    isBusy.value = false
  }
}

async function confirmTotpSetup(): Promise<void> {
  if (!totpConfirmCode.value.trim()) return
  isBusy.value = true
  try {
    const res = await authService.confirmTotp(totpConfirmCode.value.trim())
    recoveryCodes.value = res.recovery_codes
    totpSetup.value = null
    totpConfirmCode.value = ''
    await fetchStatus()
    notificationStore.showNotification({
      type: 'success',
      message: t('mfa.totp_enabled_toast'),
    })
  } catch (err) {
    await notifyError(err)
  } finally {
    isBusy.value = false
  }
}

async function disableTotp(): Promise<void> {
  if (!disableTotpPassword.value) return
  isBusy.value = true
  try {
    await authService.disableTotp(disableTotpPassword.value)
    disableTotpPassword.value = ''
    showDisableTotpForm.value = false
    await fetchStatus()
    notificationStore.showNotification({
      type: 'success',
      message: t('mfa.totp_disabled_toast'),
    })
  } catch (err) {
    await notifyError(err)
  } finally {
    isBusy.value = false
  }
}

async function regenerateCodes(): Promise<void> {
  if (!regenPassword.value) return
  isBusy.value = true
  try {
    const res = await authService.regenerateRecoveryCodes(regenPassword.value)
    recoveryCodes.value = res.recovery_codes
    regenPassword.value = ''
    showRegenForm.value = false
    await fetchStatus()
    notificationStore.showNotification({
      type: 'success',
      message: t('mfa.recovery_regenerated_toast'),
    })
  } catch (err) {
    await notifyError(err)
  } finally {
    isBusy.value = false
  }
}

async function addPasskey(): Promise<void> {
  if (!passkeyName.value.trim() || !passkeyPassword.value) return
  isBusy.value = true
  try {
    const options = await authService.getPasskeyRegistrationOptions(passkeyPassword.value)
    const credential = await createPasskeyCredential(options.publicKey)
    const res = await authService.registerPasskey({
      registration_token: options.registration_token,
      name: passkeyName.value.trim(),
      credential,
    })
    passkeyName.value = ''
    passkeyPassword.value = ''
    if (res.recovery_codes?.length) {
      recoveryCodes.value = res.recovery_codes
    }
    await fetchStatus()
    notificationStore.showNotification({
      type: 'success',
      message: t('mfa.passkey_added_toast'),
    })
  } catch (err) {
    await notifyError(err)
  } finally {
    isBusy.value = false
  }
}

async function confirmDeletePasskey(): Promise<void> {
  if (deletingPasskeyId.value === null || !deletePasskeyPassword.value) return
  isBusy.value = true
  try {
    await authService.deletePasskey(deletingPasskeyId.value, deletePasskeyPassword.value)
    deletingPasskeyId.value = null
    deletePasskeyPassword.value = ''
    await fetchStatus()
    notificationStore.showNotification({
      type: 'success',
      message: t('mfa.passkey_removed_toast'),
    })
  } catch (err) {
    await notifyError(err)
  } finally {
    isBusy.value = false
  }
}

async function copyText(text: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(text)
    notificationStore.showNotification({
      type: 'success',
      message: t('mfa.copied_toast'),
    })
  } catch {
    // Ignore clipboard permission errors silently
  }
}

function downloadRecoveryCodes(): void {
  const blob = new Blob([`${recoveryCodes.value.join('\n')}\n`], {
    type: 'text/plain;charset=utf-8',
  })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = 'invoiceshelf-recovery-codes.txt'
  link.click()
  URL.revokeObjectURL(url)
}

function formatDate(iso: string | null): string {
  if (!iso) return '—'
  return new Date(iso).toLocaleDateString()
}

onMounted(() => {
  void fetchStatus()
})
</script>

<template>
  <BaseSettingCard
    :title="$t('mfa.section_title')"
    :description="$t('mfa.section_description')"
    class="mt-6"
  >
    <div v-if="isLoading" class="py-6 text-center">
      <BaseSpinner class="w-6 h-6 mx-auto text-primary-500" />
    </div>

    <div v-else-if="status" class="space-y-6 mt-4">
      <!-- Overall status -->
      <div class="flex flex-wrap items-center justify-between gap-3 p-4 rounded-xl border border-line-default bg-surface-secondary">
        <div class="flex items-center gap-3">
          <span
            :class="[
              'px-2.5 py-1 text-xs font-semibold rounded-md',
              status.mfa_enabled
                ? 'bg-status-green-bg text-status-green'
                : 'bg-status-yellow-bg text-status-yellow',
            ]"
          >
            {{ status.mfa_enabled ? $t('mfa.status_enabled') : $t('mfa.status_disabled') }}
          </span>
          <span v-if="status.mfa_enabled" class="text-sm text-muted">
            {{ $t('mfa.recovery_codes_remaining', { count: status.recovery_codes_remaining }) }}
          </span>
        </div>
      </div>

      <!-- One-time recovery codes reveal -->
      <div
        v-if="recoveryCodes.length"
        role="alert"
        class="p-4 rounded-xl border border-line-default bg-alert-warning-bg text-alert-warning-text space-y-3"
      >
        <div>
          <h4 class="font-semibold">
            {{ $t('mfa.recovery_codes_title') }}
          </h4>
          <p class="mt-1 text-sm">
            {{ $t('mfa.recovery_codes_warning') }}
          </p>
        </div>

        <ul class="grid grid-cols-2 gap-2 font-mono text-sm sm:grid-cols-4">
          <li
            v-for="code in recoveryCodes"
            :key="code"
            class="px-3 py-1.5 rounded-md bg-surface text-heading border border-line-light text-center"
          >
            {{ code }}
          </li>
        </ul>

        <div class="flex flex-wrap gap-2">
          <BaseButton
            type="button"
            size="sm"
            variant="primary-outline"
            @click="copyText(recoveryCodes.join('\n'))"
          >
            {{ $t('mfa.copy_codes') }}
          </BaseButton>
          <BaseButton
            type="button"
            size="sm"
            variant="primary-outline"
            @click="downloadRecoveryCodes"
          >
            {{ $t('mfa.download_codes') }}
          </BaseButton>
          <BaseButton
            type="button"
            size="sm"
            variant="gray"
            @click="recoveryCodes = []"
          >
            {{ $t('mfa.codes_saved_dismiss') }}
          </BaseButton>
        </div>
      </div>

      <!-- Authenticator App (TOTP) -->
      <section class="p-4 rounded-xl border border-line-default bg-surface space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <h3 class="font-semibold text-heading">
              {{ $t('mfa.totp_title') }}
            </h3>
            <p class="mt-1 text-sm text-muted">
              {{ $t('mfa.totp_description') }}
            </p>
          </div>
          <span
            v-if="status.totp_enabled"
            class="px-2 py-0.5 text-xs font-medium rounded-md bg-status-green-bg text-status-green"
          >
            {{ $t('mfa.active_badge') }}
          </span>
        </div>

        <!-- TOTP enabled state -->
        <div v-if="status.totp_enabled" class="space-y-4">
          <div class="flex flex-wrap gap-2">
            <BaseButton
              type="button"
              size="sm"
              variant="primary-outline"
              @click="showRegenForm = !showRegenForm; showDisableTotpForm = false"
            >
              {{ $t('mfa.regenerate_recovery_codes') }}
            </BaseButton>
            <BaseButton
              type="button"
              size="sm"
              variant="danger"
              @click="showDisableTotpForm = !showDisableTotpForm; showRegenForm = false"
            >
              {{ $t('mfa.disable_totp') }}
            </BaseButton>
          </div>

          <form
            v-if="showRegenForm"
            class="flex flex-col gap-3 p-3 rounded-lg bg-surface-secondary sm:flex-row sm:items-end"
            @submit.prevent="regenerateCodes"
          >
            <BaseInputGroup :label="$t('mfa.current_password')" class="flex-1" required>
              <BaseInput v-model="regenPassword" type="password" revealable autocomplete="current-password" />
            </BaseInputGroup>
            <BaseButton type="submit" size="sm" :loading="isBusy" :disabled="isBusy || !regenPassword">
              {{ $t('mfa.confirm_regenerate') }}
            </BaseButton>
          </form>

          <form
            v-if="showDisableTotpForm"
            class="flex flex-col gap-3 p-3 rounded-lg bg-surface-secondary sm:flex-row sm:items-end"
            @submit.prevent="disableTotp"
          >
            <BaseInputGroup :label="$t('mfa.current_password')" class="flex-1" required>
              <BaseInput v-model="disableTotpPassword" type="password" revealable autocomplete="current-password" />
            </BaseInputGroup>
            <BaseButton type="submit" size="sm" variant="danger" :loading="isBusy" :disabled="isBusy || !disableTotpPassword">
              {{ $t('mfa.confirm_disable') }}
            </BaseButton>
          </form>
        </div>

        <!-- TOTP setup QR confirmation -->
        <div v-else-if="totpSetup" class="space-y-4">
          <p class="text-sm text-body">
            {{ $t('mfa.totp_scan_qr_help') }}
          </p>

          <div class="flex flex-col items-start gap-4 sm:flex-row sm:items-center">
            <img
              :src="totpSetup.qr_code_data_uri"
              :alt="$t('mfa.totp_qr_alt')"
              class="w-44 h-44 rounded-lg border border-line-default bg-surface p-2"
            />
            <div class="space-y-2 min-w-0">
              <p class="text-xs font-medium text-muted">
                {{ $t('mfa.totp_manual_key') }}
              </p>
              <code class="block px-3 py-2 text-sm font-mono break-all rounded-md bg-surface-secondary text-heading border border-line-light">
                {{ totpSetup.secret }}
              </code>
              <BaseButton
                type="button"
                size="xs"
                variant="primary-outline"
                @click="copyText(totpSetup.secret)"
              >
                {{ $t('mfa.copy_secret') }}
              </BaseButton>
            </div>
          </div>

          <form
            class="flex flex-col gap-3 sm:flex-row sm:items-end"
            @submit.prevent="confirmTotpSetup"
          >
            <BaseInputGroup :label="$t('mfa.totp_code_label')" class="flex-1" required>
              <BaseInput
                v-model="totpConfirmCode"
                autocomplete="one-time-code"
                inputmode="numeric"
                placeholder="123456"
              />
            </BaseInputGroup>
            <BaseButton type="submit" :loading="isBusy" :disabled="isBusy || !totpConfirmCode.trim()">
              {{ $t('mfa.confirm_enable') }}
            </BaseButton>
            <BaseButton type="button" variant="gray" @click="totpSetup = null; totpConfirmCode = ''">
              {{ $t('general.cancel') }}
            </BaseButton>
          </form>
        </div>

        <!-- TOTP not enabled yet -->
        <form
          v-else
          class="flex flex-col gap-3 sm:flex-row sm:items-end"
          @submit.prevent="startTotpSetup"
        >
          <BaseInputGroup :label="$t('mfa.current_password')" class="flex-1" required>
            <BaseInput v-model="totpPassword" type="password" revealable autocomplete="current-password" />
          </BaseInputGroup>
          <BaseButton type="submit" :loading="isBusy" :disabled="isBusy || !totpPassword">
            {{ $t('mfa.enable_totp') }}
          </BaseButton>
        </form>
      </section>

      <!-- Passkeys / WebAuthn -->
      <section class="p-4 rounded-xl border border-line-default bg-surface space-y-4">
        <div>
          <h3 class="font-semibold text-heading">
            {{ $t('mfa.passkeys_title') }}
          </h3>
          <p class="mt-1 text-sm text-muted">
            {{ $t('mfa.passkeys_description') }}
          </p>
        </div>

        <p
          v-if="!webAuthnSupported"
          class="p-3 text-sm rounded-lg bg-status-yellow-bg text-status-yellow"
        >
          {{ $t('mfa.webauthn_not_supported') }}
        </p>

        <div v-if="status.passkeys.length" class="divide-y divide-line-light">
          <div
            v-for="passkey in status.passkeys"
            :key="passkey.id"
            class="py-3 space-y-3"
          >
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <p class="font-medium text-heading">{{ passkey.name }}</p>
                <p class="text-xs text-muted">
                  {{ $t('mfa.passkey_meta', { created: formatDate(passkey.created_at), used: formatDate(passkey.last_used_at) }) }}
                </p>
              </div>
              <BaseButton
                type="button"
                size="xs"
                variant="gray"
                @click="deletingPasskeyId = passkey.id; deletePasskeyPassword = ''"
              >
                {{ $t('mfa.remove_passkey') }}
              </BaseButton>
            </div>

            <form
              v-if="deletingPasskeyId === passkey.id"
              class="flex flex-col gap-3 p-3 rounded-lg bg-surface-secondary sm:flex-row sm:items-end"
              @submit.prevent="confirmDeletePasskey"
            >
              <BaseInputGroup :label="$t('mfa.current_password')" class="flex-1" required>
                <BaseInput v-model="deletePasskeyPassword" type="password" revealable autocomplete="current-password" />
              </BaseInputGroup>
              <BaseButton type="submit" size="sm" variant="danger" :loading="isBusy" :disabled="isBusy || !deletePasskeyPassword">
                {{ $t('mfa.confirm_remove') }}
              </BaseButton>
              <BaseButton type="button" size="sm" variant="gray" @click="deletingPasskeyId = null">
                {{ $t('general.cancel') }}
              </BaseButton>
            </form>
          </div>
        </div>

        <p v-else class="text-sm text-muted">
          {{ $t('mfa.no_passkeys') }}
        </p>

        <form
          v-if="webAuthnSupported"
          class="grid grid-cols-1 gap-3 pt-3 border-t border-line-light md:grid-cols-12 md:items-end"
          @submit.prevent="addPasskey"
        >
          <BaseInputGroup :label="$t('mfa.passkey_name_label')" class="md:col-span-5" required>
            <BaseInput
              v-model="passkeyName"
              type="text"
              :placeholder="$t('mfa.passkey_name_placeholder')"
            />
          </BaseInputGroup>
          <BaseInputGroup :label="$t('mfa.current_password')" class="md:col-span-4" required>
            <BaseInput v-model="passkeyPassword" type="password" revealable autocomplete="current-password" />
          </BaseInputGroup>
          <div class="md:col-span-3">
            <BaseButton
              type="submit"
              variant="primary-outline"
              class="w-full justify-center"
              :loading="isBusy"
              :disabled="isBusy || !passkeyName.trim() || !passkeyPassword"
            >
              {{ $t('mfa.add_passkey') }}
            </BaseButton>
          </div>
        </form>

        <div
          v-if="status.mfa_enabled && !status.totp_enabled"
          class="pt-3 border-t border-line-light space-y-3"
        >
          <BaseButton
            type="button"
            size="sm"
            variant="primary-outline"
            @click="showRegenForm = !showRegenForm"
          >
            {{ $t('mfa.regenerate_recovery_codes') }}
          </BaseButton>
          <form
            v-if="showRegenForm"
            class="flex flex-col gap-3 p-3 rounded-lg bg-surface-secondary sm:flex-row sm:items-end"
            @submit.prevent="regenerateCodes"
          >
            <BaseInputGroup :label="$t('mfa.current_password')" class="flex-1" required>
              <BaseInput v-model="regenPassword" type="password" revealable autocomplete="current-password" />
            </BaseInputGroup>
            <BaseButton type="submit" size="sm" :loading="isBusy" :disabled="isBusy || !regenPassword">
              {{ $t('mfa.confirm_regenerate') }}
            </BaseButton>
          </form>
        </div>
      </section>

      <!-- Proxmox CLI break-glass info -->
      <div class="p-4 rounded-xl border border-line-light bg-surface-secondary text-sm text-muted space-y-1">
        <p class="font-medium text-heading">
          {{ $t('mfa.break_glass_title') }}
        </p>
        <p>
          {{ $t('mfa.break_glass_description') }}
        </p>
        <code class="block mt-1 text-xs font-mono text-body">
          php artisan mfa:emergency-code &lt;email&gt; / php artisan mfa:reset &lt;email&gt;
        </code>
      </div>
    </div>
  </BaseSettingCard>
</template>

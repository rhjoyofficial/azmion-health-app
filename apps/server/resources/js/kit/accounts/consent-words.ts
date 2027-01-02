// Consent texts and the places a consent was given, in words (AD-57). The server sends codes; one
// that has no words yet (a new text, a newer server) is shown as it is, so that support can read it.
import type { Translate } from '@/kit/i18n/i18n';

export const TEXT_KEYS: readonly string[] = [
    'signup_required',
    'signup_optional',
    'family_membership',
    'caregiver_link',
    'dependant_permission',
    'doctor_onboarding',
    'invitee_call',
    'consult_consent',
    'referral_share',
    'pharmacy_send',
];

const CONTEXTS: readonly string[] = [
    'signup',
    'reconsent',
    'consult',
    'pharmacy_send',
    'referral',
    'bionic_link',
    'caregiver_link',
    'settings',
    'doctor_onboarding',
    'call_invite',
    'family',
    'dependant',
];

export function consentTextName(t: Translate, key: string): string {
    return TEXT_KEYS.includes(key) ? t(`accounts.admin.text_key.${key}`) : key;
}

export function consentPlace(t: Translate, context: string): string {
    return CONTEXTS.includes(context)
        ? t(`accounts.admin.log.context.${context}`)
        : context;
}

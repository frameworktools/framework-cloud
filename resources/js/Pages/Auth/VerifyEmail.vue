<script setup>
import { computed, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import AuthLayout from '@/Layouts/AuthLayout.vue';
import UiButton from '@/Components/UiButton.vue';
import UiCallout from '@/Components/UiCallout.vue';
import UiInput from '@/Components/UiInput.vue';

const props = defineProps({
    pendingEmail: { type: String, default: null },
    placeholder: { type: Boolean, default: false },
});

const page = usePage();
const sent = computed(() => page.props.flash.status === 'verification-link-sent');
const resendError = computed(() => page.props.errors?.email);

const description = computed(() => props.pendingEmail
    ? `Open the link sent to ${props.pendingEmail} to confirm it.`
    : 'Check your inbox to confirm your new email address.');

// An account whose address was released, or whose pending email is wrong, names another
const changing = ref(props.placeholder && !props.pendingEmail);
const form = useForm({ email: props.pendingEmail ?? '' });
const change = () => form.transform((data) => ({ email: data.email.trim().toLowerCase() }))
    .patch('/verify-email/email', { preserveScroll: true, onSuccess: () => { changing.value = false; } });

const resend = () => router.post('/verify-email/send', {}, { preserveScroll: true });
const logout = () => router.post('/logout');
</script>

<template>
    <Head title="Email verification" />

    <AuthLayout title="Email verification" :description="description">
        <UiCallout v-if="sent" variant="success" heading="Sent">
            A fresh verification link is on its way.
        </UiCallout>

        <form v-if="changing" class="flex flex-col gap-4" @submit.prevent="change">
            <UiInput v-model="form.email" label="Sign-in email" type="email" placeholder="you@example.org" required :error="form.errors.email" />
            <UiButton type="submit" class="w-full" :disabled="form.processing">Send link</UiButton>
        </form>
        <template v-else>
            <p v-if="resendError" class="text-sm text-red-600 dark:text-red-400">{{ resendError }}</p>
            <UiButton class="w-full" @click="resend">Resend verification email</UiButton>
            <UiButton v-if="pendingEmail || placeholder" variant="outline" class="w-full" @click="changing = true">Change email</UiButton>
        </template>
        <UiButton variant="ghost" class="w-full" @click="logout">Sign out</UiButton>
    </AuthLayout>
</template>

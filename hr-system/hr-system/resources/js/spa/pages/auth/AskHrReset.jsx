// /ask-hr: "Ask HR to reset my password", for people who can't use the email link. The
// answer is the same whether or not the email has an account (nobody can probe for emails).
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { useState } from 'react';
import { Link } from 'react-router-dom';
import api from '../../api/client';
import useApiForm from '../../hooks/useApiForm';
import GuestCard from '../../layouts/GuestCard';

export default function AskHrReset() {
    const form = useApiForm({ email: '' });
    const [sent, setSent] = useState(null);

    const submit = (e) => {
        e.preventDefault();
        form.submit((data) => api.post('/auth/reset-requests', data), {
            onSuccess: (res) => setSent(res.data.message),
        });
    };

    return (
        <GuestCard
            title="Ask HR to reset your password"
            intro="Can't use the email link? Enter your work email and HR will be told. They'll confirm it's you and give you a temporary password."
        >
            {sent ? (
                <div className="space-y-4">
                    <p role="status" className="rounded-md bg-success-bg p-4 text-sm text-success">{sent}</p>
                    <Link to="/login" className="block text-center text-sm text-primary-text hover:underline">Back to sign in</Link>
                </div>
            ) : (
                <form onSubmit={submit} className="space-y-4" noValidate>
                    <div>
                        <InputLabel htmlFor="email" value="Work email" />
                        <TextInput id="email" type="email" className="mt-1 block w-full" value={form.data.email} onChange={form.field('email')} autoComplete="username" autoFocus />
                        <InputError message={form.errors.email} className="mt-1" />
                    </div>
                    <PrimaryButton className="w-full justify-center" disabled={form.processing}>
                        {form.processing ? 'Sending…' : 'Send request to HR'}
                    </PrimaryButton>
                    <Link to="/login" className="block text-center text-sm text-muted hover:underline">Back to sign in</Link>
                </form>
            )}
        </GuestCard>
    );
}

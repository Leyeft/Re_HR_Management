// Profile page (everyone): read-only account details, email verification banner, and a link to change
// the password. Name, email and photo are managed by HR (Employees page), not by the person.
import { useEffect, useState } from 'react';
import { useDispatch, useSelector } from 'react-redux';
import { Link, useSearchParams } from 'react-router-dom';
import api from '../api/client';
import Avatar from '../components/Avatar';
import { formatDateTime } from '../utils/time';
import { canSeeSalary, formatSalary } from '../utils/money';
import Page, { Card } from '../components/Page';
import { fetchMe, selectAuth } from '../store/authSlice';
import { toastError, toastSuccess } from '../store/toastSlice';

const ROLE_LABELS = { admin: 'Admin', hr: 'HR', employee: 'Employee' };

export default function Profile() {
    const { user, employee } = useSelector(selectAuth);

    return (
        <Page title="Profile" width="max-w-3xl">
            <Card title="Your account">
                <div className="mb-6 flex items-center gap-4">
                    <Avatar user={user} size="lg" />
                    <div className="min-w-0">
                        <p className="truncate text-lg font-medium text-content">{user.name}</p>
                        <p className="truncate text-sm text-muted">{user.email}</p>
                    </div>
                </div>
                <dl className="grid grid-cols-2 gap-4 text-sm sm:grid-cols-3">
                    <Item label="Role">{ROLE_LABELS[user.role]}</Item>
                    <Item label="Employee ID">{employee?.employee_code ?? '—'}</Item>
                    <Item label="Department">{employee?.department?.name ?? '—'}</Item>
                    <Item label="Rank">{employee?.rank_label ?? '—'}</Item>
                    {canSeeSalary(employee) && <Item label="Monthly salary">{formatSalary(employee.salary)}</Item>}
                </dl>
                <p className="mt-4 text-xs text-muted">
                    Your name, email, photo, role, department, rank and salary are managed by HR. To change any of them, ask HR.
                    Only you, HR and Admin can see your salary.
                    {user.last_login_at && ` Last sign-in: ${formatDateTime(user.last_login_at)}.`}
                </p>
            </Card>

            <VerifyEmailBanner user={user} />
            <PasswordLink />
        </Page>
    );
}

function Item({ label, children }) {
    return (
        <div>
            <dt className="text-xs uppercase tracking-wide text-muted">{label}</dt>
            <dd className="mt-1 font-medium text-content">{children}</dd>
        </div>
    );
}

// Unverified email: offer to send the link. Coming back from the link (?verified=1)
// shows a confirmation and refreshes the account so the banner disappears.
function VerifyEmailBanner({ user }) {
    const dispatch = useDispatch();
    const [params, setParams] = useSearchParams();
    const [sending, setSending] = useState(false);
    const [sent, setSent] = useState(null);

    useEffect(() => {
        if (params.get('verified') === '1') {
            dispatch(toastSuccess('Thanks — your email address is verified.'));
            dispatch(fetchMe());
            setParams({}, { replace: true });
        }
    }, [params, dispatch, setParams]);

    if (user.email_verified_at) return null;

    const send = async () => {
        setSending(true);
        try {
            const { data } = await api.post('/profile/verification-email');
            setSent(data.message);
        } catch (err) {
            dispatch(toastError(err.message));
        } finally {
            setSending(false);
        }
    };

    return (
        <div role="status" className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-warning bg-warning-bg p-4 text-sm text-warning">
            <span>{sent ?? `Your email address (${user.email}) isn't verified yet.`}</span>
            {!sent && (
                <button type="button" onClick={send} disabled={sending} className="rounded-md bg-surface px-3 py-1.5 font-medium text-warning shadow-sm hover:bg-bg disabled:opacity-50">
                    {sending ? 'Sending…' : 'Send verification email'}
                </button>
            )}
        </div>
    );
}

// The password form has its own page (ChangePassword.jsx); here is just the link to it.
function PasswordLink() {
    return (
        <Card>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h3 className="text-lg font-medium text-content">Password</h3>
                    <p className="mt-1 text-sm text-muted">Change the password you sign in with.</p>
                </div>
                <Link to="/profile/password" className="rounded-md border border-line bg-surface px-4 py-2 text-sm font-medium text-content hover:bg-bg">
                    Change password
                </Link>
            </div>
        </Card>
    );
}

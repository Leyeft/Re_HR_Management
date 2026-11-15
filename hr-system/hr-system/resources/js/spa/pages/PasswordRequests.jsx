import SelectInput from '@/Components/SelectInput';
import { useEffect, useState } from 'react';
import { useDispatch, useSelector } from 'react-redux';
import { Link, useSearchParams } from 'react-router-dom';
import Page, { LoadError } from '../components/Page';
import Pagination from '../components/Pagination';
import Spinner, { PageLoader } from '../components/Spinner';
import TemporaryPasswordModal from '../components/TemporaryPasswordModal';
import { dismissPasswordRequest, fetchPasswordRequests, resetPasswordRequest } from '../store/passwordRequestsSlice';
import { toastError, toastSuccess } from '../store/toastSlice';
import { formatDateTime, timeAgo } from '../utils/time';

const STATUS = {
    pending: ['Waiting', 'bg-warning-bg text-warning'],
    done: ['Reset', 'bg-success-bg text-success'],
    dismissed: ['Closed', 'bg-bg text-muted'],
};

/**
 * /hr/password-requests (HR/Admin): people who asked from the sign-in page for their password
 * to be reset. Confirm it's really them (in person or by phone), then Reset gives a temporary
 * password, shown once. Close a request you can't confirm. HR doesn't see Admins' requests.
 */
export default function PasswordRequests() {
    const dispatch = useDispatch();
    const [params, setParams] = useSearchParams();
    const { items, meta, status, error } = useSelector((state) => state.passwordRequests);
    const [busyId, setBusyId] = useState(null);
    const [result, setResult] = useState(null);
    const query = params.toString();

    const load = () => dispatch(fetchPasswordRequests(Object.fromEntries(params)));
    useEffect(() => {
        load();
    }, [query]); // eslint-disable-line react-hooks/exhaustive-deps

    const act = async (req, thunk) => {
        setBusyId(req.id);
        try {
            const res = await dispatch(thunk(req.id)).unwrap();
            if (res.temporary_password) {
                setResult({ name: req.user.name, password: res.temporary_password });
            } else {
                dispatch(toastSuccess(res.message));
            }
        } catch (e) {
            dispatch(toastError(e.message));
        } finally {
            setBusyId(null);
        }
    };

    return (
        <Page title="Password requests" width="max-w-5xl">
            <p className="text-sm text-muted">
                People who can't sign in and asked HR to reset their password. <strong>Confirm it's really them</strong> (in person or by
                phone) before clicking Reset. They'll get a temporary password and must choose their own when they sign in.
            </p>

            <div className="flex items-end gap-3">
                <label className="block text-xs font-medium text-muted">
                    Status
                    <SelectInput
                        className="mt-1 block py-1.5 text-sm"
                        value={params.get('status') ?? ''}
                        onChange={(e) => setParams(e.target.value ? { status: e.target.value } : {})}
                    >
                        <option value="">All</option>
                        <option value="pending">Waiting</option>
                        <option value="done">Reset</option>
                        <option value="dismissed">Closed</option>
                    </SelectInput>
                </label>
            </div>

            {status === 'failed' && <LoadError message={error} onRetry={load} />}

            <section className="relative rounded-lg bg-surface shadow">
                {status === 'loading' && items.length > 0 && (
                    <div className="absolute right-4 top-3"><Spinner className="h-5 w-5 text-primary-text" label="Updating" /></div>
                )}
                {status === 'loading' && !items.length ? (
                    <PageLoader label="Loading requests…" />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-bg text-left text-xs uppercase tracking-wide text-muted">
                                <tr>
                                    <th className="p-3">Person</th>
                                    <th className="p-3">Department</th>
                                    <th className="p-3">Asked</th>
                                    <th className="p-3">Status</th>
                                    <th className="p-3 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((req) => {
                                    const [label, style] = STATUS[req.status] ?? [req.status, 'bg-bg text-muted'];
                                    return (
                                        <tr key={req.id} className={`border-t border-line align-top ${req.status === 'pending' ? 'bg-info-bg' : ''}`}>
                                            <td className="p-3">
                                                {req.employee ? (
                                                    <Link to={`/employees/${req.employee.id}`} className="font-medium text-primary-text hover:underline">{req.user.name}</Link>
                                                ) : (
                                                    <span className="font-medium">{req.user.name}</span>
                                                )}
                                                <div className="text-xs text-muted">{req.user.email}</div>
                                                {req.employee && <div className="font-mono text-xs text-muted">ID: {req.employee.employee_code}</div>}
                                            </td>
                                            <td className="p-3">{req.employee?.department ?? '—'}</td>
                                            <td className="p-3" title={formatDateTime(req.requested_at)}>
                                                {timeAgo(req.last_asked_at)}
                                            </td>
                                            <td className="p-3">
                                                <span className={`rounded px-2 py-1 text-xs ${style}`}>{label}</span>
                                                {req.handled_by && (
                                                    <div className="mt-1 text-xs text-muted">by {req.handled_by}, {formatDateTime(req.handled_at)}</div>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap p-3 text-right">
                                                {req.status === 'pending' && !req.user.removed ? (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() => act(req, resetPasswordRequest)}
                                                            disabled={busyId === req.id}
                                                            className="me-2 rounded-md bg-primary px-3 py-1.5 text-white hover:bg-primary-hover disabled:opacity-50"
                                                        >
                                                            {busyId === req.id ? '…' : 'Reset password'}
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => act(req, dismissPasswordRequest)}
                                                            disabled={busyId === req.id}
                                                            className="rounded-md border border-line px-3 py-1.5 hover:bg-bg disabled:opacity-50"
                                                        >
                                                            Close
                                                        </button>
                                                    </>
                                                ) : (
                                                    <span className="text-muted">—</span>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                                {status === 'succeeded' && !items.length && (
                                    <tr>
                                        <td colSpan="5" className="p-6 text-center text-muted">No password requests.</td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}
                <div className="px-4 pb-4">
                    <Pagination meta={meta} onPage={(page) => setParams({ ...Object.fromEntries(params), page: String(page) })} label="requests" />
                </div>
            </section>

            <TemporaryPasswordModal result={result} onClose={() => setResult(null)} />
        </Page>
    );
}

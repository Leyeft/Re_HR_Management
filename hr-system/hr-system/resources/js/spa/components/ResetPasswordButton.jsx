import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { useState } from 'react';
import { useDispatch } from 'react-redux';
import { resetEmployeePassword } from '../store/passwordRequestsSlice';
import { toastError } from '../store/toastSlice';
import TemporaryPasswordModal from './TemporaryPasswordModal';

/**
 * "Reset password" on an employee's page (HR/Admin), e.g. when the person is at the HR desk.
 * Asks first, then shows the temporary password once.
 */
export default function ResetPasswordButton({ employee }) {
    const dispatch = useDispatch();
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState(null);
    const name = employee.user?.name;

    const reset = async () => {
        setBusy(true);
        try {
            const res = await dispatch(resetEmployeePassword(employee.id)).unwrap();
            setConfirming(false);
            setResult({ name, password: res.temporary_password });
        } catch (e) {
            dispatch(toastError(e.message));
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <button type="button" onClick={() => setConfirming(true)} className="rounded-md border border-line bg-surface px-4 py-2 text-sm font-medium hover:bg-bg">
                Reset password
            </button>

            <Modal show={confirming} onClose={() => setConfirming(false)} maxWidth="md">
                <div className="p-6">
                    <h2 className="text-lg font-medium text-content">Reset {name}'s password?</h2>
                    <p className="mt-2 text-sm text-muted">
                        Only do this once you've confirmed it's really them. Their current password stops working, and you'll get a temporary
                        one to give them. They must choose their own when they sign in.
                    </p>
                    <div className="mt-6 flex justify-end gap-3">
                        <SecondaryButton type="button" onClick={() => setConfirming(false)}>Back</SecondaryButton>
                        <PrimaryButton type="button" onClick={reset} disabled={busy}>{busy ? 'Resetting…' : 'Reset password'}</PrimaryButton>
                    </div>
                </div>
            </Modal>

            <TemporaryPasswordModal result={result} onClose={() => setResult(null)} />
        </>
    );
}

import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import { useState } from 'react';

/**
 * Shows the temporary password HR just created, once. It isn't stored anywhere readable, so
 * closing this means it can't be shown again (reset again if it's lost).
 * Props: result = { name, password } or null, onClose.
 */
export default function TemporaryPasswordModal({ result, onClose }) {
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(result.password);
            setCopied(true);
        } catch {
            setCopied(false);
        }
    };

    const close = () => {
        setCopied(false);
        onClose();
    };

    return (
        <Modal show={!!result} onClose={close} maxWidth="md" closeable={false}>
            {result && (
                <div className="p-6">
                    <h2 className="text-lg font-medium text-content">Temporary password for {result.name}</h2>
                    <p className="mt-2 text-sm text-muted">
                        Give it to them in person or by phone. They must choose their own password when they sign in.
                    </p>
                    <div className="mt-4 flex items-center gap-2">
                        <code className="flex-1 select-all rounded-md border border-line bg-bg px-3 py-2 text-center font-mono text-lg tracking-wider text-content">
                            {result.password}
                        </code>
                        <button type="button" onClick={copy} className="rounded-md border border-line bg-surface px-3 py-2 text-sm hover:bg-bg">
                            {copied ? 'Copied ✓' : 'Copy'}
                        </button>
                    </div>
                    <p className="mt-3 rounded-md bg-warning-bg px-3 py-2 text-xs text-warning">
                        This is the only time it is shown. If it's lost, reset the password again.
                    </p>
                    <div className="mt-6 flex justify-end">
                        <PrimaryButton type="button" onClick={close}>Done</PrimaryButton>
                    </div>
                </div>
            )}
        </Modal>
    );
}

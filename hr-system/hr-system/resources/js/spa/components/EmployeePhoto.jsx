// Profile photo controls for Admin/HR on an employee's page: pick → preview → upload, or remove.
// People can't change their own photo; HR does it here. The server checks the file again
// (type, size, real image) and who may change it (only an Admin changes an Admin's photo).
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { useEffect, useRef, useState } from 'react';
import { useDispatch, useSelector } from 'react-redux';
import api from '../api/client';
import { selectAuth, userUpdated } from '../store/authSlice';
import { currentEmployeeUpdated } from '../store/employeesSlice';
import { toastSuccess } from '../store/toastSlice';
import Avatar from './Avatar';

const MAX_BYTES = 2 * 1024 * 1024;
const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

export default function EmployeePhoto({ employee, canEdit }) {
    const dispatch = useDispatch();
    const { user: me } = useSelector(selectAuth);
    const inputRef = useRef(null);
    const [file, setFile] = useState(null);
    const [preview, setPreview] = useState(null);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const user = employee.user;

    // Free the preview's memory when it changes or the page closes.
    useEffect(() => () => preview && URL.revokeObjectURL(preview), [preview]);

    const choose = (e) => {
        const picked = e.target.files?.[0];
        e.target.value = ''; // allow picking the same file again
        setError(null);
        if (!picked) return;
        if (!TYPES.includes(picked.type)) return setError('Please choose a JPG, PNG or WebP photo.');
        if (picked.size > MAX_BYTES) return setError('The photo can be at most 2 MB.');
        setFile(picked);
        setPreview(URL.createObjectURL(picked));
    };

    const cancel = () => {
        setFile(null);
        setPreview(null);
    };

    // Show the saved employee; if HR changed their own photo, update the menu picture too.
    const saved = (data) => {
        dispatch(currentEmployeeUpdated(data.data));
        if (data.data.user?.id === me.id) dispatch(userUpdated(data.data.user));
        dispatch(toastSuccess(data.message));
    };

    const upload = async () => {
        setBusy(true);
        setError(null);
        try {
            const body = new FormData();
            body.append('avatar', file);
            const { data } = await api.post(`/employees/${employee.id}/avatar`, body);
            saved(data);
            cancel();
        } catch (err) {
            setError(err.errors?.avatar?.[0] ?? err.message);
        } finally {
            setBusy(false);
        }
    };

    const remove = async () => {
        setBusy(true);
        setError(null);
        try {
            const { data } = await api.delete(`/employees/${employee.id}/avatar`);
            saved(data);
        } catch (err) {
            setError(err.message);
        } finally {
            setBusy(false);
        }
    };

    if (!canEdit) return <Avatar user={user} size="lg" />;

    return (
        <div className="flex flex-col items-start gap-2">
            {preview ? (
                <img src={preview} alt="Preview of the new photo" className="h-20 w-20 rounded-full object-cover ring-2 ring-accent" />
            ) : (
                <Avatar user={user} size="lg" />
            )}

            <input ref={inputRef} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" id="avatar-input" onChange={choose} />
            <div className="flex flex-wrap items-center gap-2">
                {file ? (
                    <>
                        <PrimaryButton type="button" onClick={upload} disabled={busy}>{busy ? 'Uploading…' : 'Save photo'}</PrimaryButton>
                        <SecondaryButton type="button" onClick={cancel} disabled={busy}>Cancel</SecondaryButton>
                    </>
                ) : (
                    <>
                        <button type="button" onClick={() => inputRef.current?.click()} disabled={busy} className="text-xs font-medium text-primary-text hover:underline disabled:opacity-50">
                            {user?.avatar_url ? 'Change photo' : 'Upload photo'}
                        </button>
                        {user?.avatar_url && (
                            <button type="button" onClick={remove} disabled={busy} className="text-xs text-danger hover:underline disabled:opacity-50">
                                Remove
                            </button>
                        )}
                    </>
                )}
            </div>
            {error && <p role="alert" className="max-w-xs text-xs text-danger">{error}</p>}
        </div>
    );
}

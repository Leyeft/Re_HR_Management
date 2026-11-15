import { createSlice } from '@reduxjs/toolkit';
import api from '../api/client';
import apiThunk from './apiThunk';
import { logout, sessionEnded } from './authSlice';

/**
 * "Ask HR to reset my password" requests (HR/Admin). Resetting returns a temporary password,
 * which the page shows once; it is never kept in the store.
 */
export const fetchPasswordRequests = apiThunk('passwordRequests/fetch', async (params) => (await api.get('/password-requests', { params })).data);
export const resetPasswordRequest = apiThunk('passwordRequests/reset', async (id) => (await api.post(`/password-requests/${id}/reset`)).data);
export const dismissPasswordRequest = apiThunk('passwordRequests/dismiss', async (id) => (await api.post(`/password-requests/${id}/dismiss`)).data);
// Straight from the employee's page (no request needed).
export const resetEmployeePassword = apiThunk('passwordRequests/resetEmployee', async (employeeId) => (await api.post(`/employees/${employeeId}/reset-password`)).data);

const initialState = { items: [], meta: null, status: 'idle', error: null };

const replace = (state, { payload }) => {
    state.items = state.items.map((r) => (r.id === payload.data.id ? payload.data : r));
};

const passwordRequestsSlice = createSlice({
    name: 'passwordRequests',
    initialState,
    reducers: {},
    extraReducers: (builder) => {
        builder
            .addCase(fetchPasswordRequests.pending, (state) => {
                state.status = 'loading';
                state.error = null;
            })
            .addCase(fetchPasswordRequests.fulfilled, (state, { payload }) => {
                state.status = 'succeeded';
                state.items = payload.data;
                state.meta = payload.meta;
            })
            .addCase(fetchPasswordRequests.rejected, (state, { payload }) => {
                state.status = 'failed';
                state.error = payload?.message ?? 'Could not load password requests.';
            })
            .addCase(resetPasswordRequest.fulfilled, replace)
            .addCase(dismissPasswordRequest.fulfilled, replace)
            .addCase(logout.fulfilled, () => initialState)
            .addCase(sessionEnded, () => initialState);
    },
});

export default passwordRequestsSlice.reducer;

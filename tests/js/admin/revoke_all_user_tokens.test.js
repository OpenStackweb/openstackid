// Exercises the real revokeAllUserTokens() against the real base_actions.js request
// layer, only stubbing the transport (superagent), like tests/js/profile/actions.test.js:
// a test that mocks base_actions cannot tell a DELETE from a PUT, nor catch a missing CSRF header.
jest.mock('superagent', () => ({
    post: jest.fn(),
    get: jest.fn(),
    delete: jest.fn(),
    put: jest.fn(),
}));

import request from 'superagent';
import {revokeAllUserTokens} from '../../../resources/js/admin/edit_user/actions';

function makeChainableRequest({body = {}, status = 204, error = null} = {}) {
    const req = {};
    req.set = jest.fn(() => req);
    req.timeout = jest.fn(() => req);
    req.then = (onFulfilled, onRejected) =>
        (error ? Promise.reject(error) : Promise.resolve({body, status})).then(onFulfilled, onRejected);
    req.catch = (onRejected) => req.then(undefined, onRejected);
    return req;
}

describe('admin edit user revokeAllUserTokens (unmocked request layer)', () => {
    beforeEach(() => {
        request.post.mockReset();
        request.get.mockReset();
        request.delete.mockReset();
        request.put.mockReset();
        window.REVOKE_ALL_USER_TOKENS_ENDPOINT = 'https://idp.test/admin/api/v1/users/5/tokens';
    });

    it('sends a DELETE to the revoke all tokens endpoint with the CSRF token', async () => {
        const req = makeChainableRequest();
        request.delete.mockReturnValue(req);

        await revokeAllUserTokens('page-csrf-token');

        expect(request.delete).toHaveBeenCalledTimes(1);
        expect(request.delete).toHaveBeenCalledWith(window.REVOKE_ALL_USER_TOKENS_ENDPOINT);
        expect(req.set).toHaveBeenCalledWith({'X-CSRF-TOKEN': 'page-csrf-token'});
        expect(request.post).not.toHaveBeenCalled();
        expect(request.put).not.toHaveBeenCalled();
    });

    it('resolves when the server answers 204', async () => {
        request.delete.mockReturnValue(makeChainableRequest({status: 204}));

        await expect(revokeAllUserTokens('page-csrf-token')).resolves.toBeDefined();
    });

    it('rejects a 200 with an error body: the server admin middleware answers a denial that way, and nothing was revoked', async () => {
        request.delete.mockReturnValue(makeChainableRequest({
            status: 200,
            body: {error: 'you are not allowed to perform this operation'},
        }));

        await expect(revokeAllUserTokens('page-csrf-token')).rejects.toThrow('you are not allowed to perform this operation');
    });

    it('rejects any other success status than 204', async () => {
        request.delete.mockReturnValue(makeChainableRequest({status: 200, body: {}}));

        await expect(revokeAllUserTokens('page-csrf-token')).rejects.toThrow();
    });

    it('rejects when the server refuses the request, so the page does not reload the grid as if it had worked', async () => {
        const error = new Error('Forbidden');
        request.delete.mockReturnValue(makeChainableRequest({error}));

        await expect(revokeAllUserTokens('page-csrf-token')).rejects.toBe(error);
    });
});

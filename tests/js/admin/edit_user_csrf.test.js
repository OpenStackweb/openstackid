/**
 * @jest-environment jsdom
 */
import React from 'react';
import {render, screen, fireEvent, waitFor} from '@testing-library/react';

// What matters here is the token each click ends up sending, so the real actions run over a mocked
// superagent; only the heavy widgets that are not part of the story are stubbed.
jest.mock('superagent', () => require('../helpers/superagent_mock').superagent);
jest.mock('sweetalert2', () => jest.fn(() => Promise.resolve({value: true})));
jest.mock('../../../resources/js/components/rich_text_editor', () => () => null);
jest.mock('../../../resources/js/components/navbar/navbar', () => () => null);
jest.mock('../../../resources/js/components/top_logo/top_logo', () => () => null);
jest.mock('../../../resources/js/components/user_actions_grid', () => () => null);
jest.mock('../../../resources/js/admin/edit_user/components/groups_input', () => () => null);
jest.mock('../../../resources/js/admin/edit_user/components/profile_image_uploader/profile_image_uploader',
    () => ({onFileSelected}) => <button type="button" onClick={() => onFileSelected(new Blob(['x']))}>pick-pic</button>);
jest.mock('../../../resources/js/components/user_access_tokens_grid',
    () => ({onRevoke}) => <button type="button" onClick={() => onRevoke('token-value')}>revoke-token</button>);
jest.mock('../../../resources/js/components/password_change_panel',
    () => ({formik}) => <button type="button" onClick={() => {
        formik.setFieldValue('password', 'NewP@ssw0rd!99');
        formik.setFieldValue('password_confirmation', 'NewP@ssw0rd!99');
    }}>set-password</button>);

import Swal from 'sweetalert2';
import {requests, respondWith, respondWithStatus, reset} from '../helpers/superagent_mock';
import {EditUserPage} from '../../../resources/js/admin/edit_user/edit_user';

const PAGE_TOKEN = 'page-token';
const FRESH_TOKEN = 'fresh-token';

const props = {
    appLogo: '',
    countries: [],
    csrfToken: PAGE_TOKEN,
    fetchGroupsURL: '/admin/api/v1/groups',
    languages: [],
    menuConfig: [],
    usersListURL: '/admin/users',
    passwordPolicy: {min_length: 8, max_length: 64, shape_pattern: '.*', allowed_special_characters: '.', shape_warning: ''},
    initialValues: {
        id: 7, first_name: 'Ana', last_name: 'Perez', email: 'ana@example.com', second_email: '', third_email: '',
        post_code: '1824', bio: '', statement_of_interest: '', has_password_set: true, groups: [],
    },
};

const tokenOf = (req) => req.headers['X-CSRF-TOKEN'];
const lastDelete = () => requests.filter((r) => r.method === 'DELETE').pop();
const putTo = (suffix) => requests.filter((r) => r.method === 'PUT' && r.url.endsWith(suffix));

beforeAll(() => {
    Object.assign(window, {
        SAVE_PROFILE_ENDPOINT: '/admin/api/v1/users/7',
        SAVE_PIC_ENDPOINT: '/admin/api/v1/users/7/pic',
        REVOKE_ACCESS_TOKENS_ENDPOINT: '/admin/api/v1/users/me/tokens/@value?hint=%40hint',
        REVOKE_ALL_USER_TOKENS_ENDPOINT: '/admin/api/v1/users/7/tokens',
        GET_USER_ACTIONS_ENDPOINT: '/admin/api/v1/users/7/actions',
        GET_USER_ACCESS_TOKENS_ENDPOINT: '/admin/api/v1/access-tokens',
    });
});

beforeEach(() => {
    reset();
    Swal.mockClear();
});

describe('EditUserPage CSRF token', () => {
    it('sends the page token when an access token is revoked', async () => {
        render(<EditUserPage {...props}/>);

        fireEvent.click(screen.getByText('revoke-token'));

        await waitFor(() => expect(lastDelete()).toBeDefined());
        expect(lastDelete().url).toContain('/tokens/token-value');
        expect(tokenOf(lastDelete())).toBe(PAGE_TOKEN);
    });

    it('sends the page token when every token of the user is revoked', async () => {
        render(<EditUserPage {...props}/>);

        fireEvent.click(screen.getByText('Revoke All Tokens'));

        await waitFor(() => expect(lastDelete()).toBeDefined());
        expect(lastDelete().url).toBe('/admin/api/v1/users/7/tokens');
        expect(tokenOf(lastDelete())).toBe(PAGE_TOKEN);
    });

    it('does not announce that the tokens were revoked when the server denied the request with a 200', async () => {
        // the server admin middleware answers a denial as a 200 with an error body
        respondWith((req) => req.method === 'DELETE' ? {error: 'you are not allowed to perform this operation'} : {});
        respondWithStatus(() => 200);
        render(<EditUserPage {...props}/>);

        fireEvent.click(screen.getByText('Revoke All Tokens'));

        // the confirmation, then the failure: never "Tokens revoked"
        await waitFor(() => expect(Swal).toHaveBeenCalledTimes(2));
        expect(Swal.mock.calls.map((c) => c[0])).not.toContain('Tokens revoked');
        expect(Swal.mock.calls[1][0]).toBe('Something went wrong!');
    });

    it('announces it when the server answered 204', async () => {
        render(<EditUserPage {...props}/>);

        fireEvent.click(screen.getByText('Revoke All Tokens'));

        await waitFor(() => expect(Swal).toHaveBeenCalledTimes(2));
        expect(Swal.mock.calls[1][0]).toBe('Tokens revoked');
    });

    it('sends the page token on save and on the picture upload', async () => {
        render(<EditUserPage {...props}/>);

        fireEvent.click(screen.getByText('pick-pic'));
        fireEvent.click(screen.getByText('Save'));

        await waitFor(() => expect(putTo('/users/7/pic')).toHaveLength(1));
        expect(tokenOf(putTo('/users/7')[0])).toBe(PAGE_TOKEN);
        expect(tokenOf(putTo('/users/7/pic')[0])).toBe(PAGE_TOKEN);
    });

    it('switches to the token the server returns when the administrator changed their own password', async () => {
        respondWith((req) => (req.method === 'PUT' && req.url.endsWith('/users/7')) ? {csrf_token: FRESH_TOKEN} : {});
        render(<EditUserPage {...props}/>);

        fireEvent.click(screen.getByText('pick-pic'));
        fireEvent.click(screen.getByText('set-password'));
        fireEvent.click(screen.getByText('Save'));

        await waitFor(() => expect(putTo('/users/7/pic')).toHaveLength(1));
        expect(tokenOf(putTo('/users/7')[0])).toBe(PAGE_TOKEN);
        expect(tokenOf(putTo('/users/7/pic')[0])).toBe(FRESH_TOKEN);

        // wait for the page to take the new token before the next click
        await waitFor(() => expect(document.getElementById('_token').value).toBe(FRESH_TOKEN));
        fireEvent.click(screen.getByText('revoke-token'));
        await waitFor(() => expect(lastDelete()).toBeDefined());
        expect(tokenOf(lastDelete())).toBe(FRESH_TOKEN);
    });

    it('revokes every token of the user with the token the server returned after the password change', async () => {
        respondWith((req) => (req.method === 'PUT' && req.url.endsWith('/users/7')) ? {csrf_token: FRESH_TOKEN} : {});
        render(<EditUserPage {...props}/>);

        fireEvent.click(screen.getByText('set-password'));
        fireEvent.click(screen.getByText('Save'));

        await waitFor(() => expect(document.getElementById('_token').value).toBe(FRESH_TOKEN));
        fireEvent.click(screen.getByText('Revoke All Tokens'));

        await waitFor(() => expect(lastDelete()).toBeDefined());
        expect(lastDelete().url).toBe('/admin/api/v1/users/7/tokens');
        expect(tokenOf(lastDelete())).toBe(FRESH_TOKEN);
    });
});

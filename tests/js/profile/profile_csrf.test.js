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
jest.mock('../../../resources/js/components/two_factor_section', () => () => null);
jest.mock('../../../resources/js/components/trusted_devices_section', () => () => null);
jest.mock('../../../resources/js/profile/components/profile_image_uploader/profile_image_uploader',
    () => ({onFileSelected}) => <button type="button" onClick={() => onFileSelected(new Blob(['x']))}>pick-pic</button>);
jest.mock('../../../resources/js/components/user_access_tokens_grid',
    () => ({onRevoke}) => <button type="button" onClick={() => onRevoke('token-value')}>revoke-token</button>);
jest.mock('../../../resources/js/components/password_change_panel',
    () => ({formik}) => <button type="button" onClick={() => {
        formik.setFieldValue('current_password', 'old-pass');
        formik.setFieldValue('password', 'NewP@ssw0rd!99');
        formik.setFieldValue('password_confirmation', 'NewP@ssw0rd!99');
    }}>set-password</button>);

import {requests, respondWith, reset} from '../helpers/superagent_mock';
import {ProfilePage} from '../../../resources/js/profile/profile';

const PAGE_TOKEN = 'page-token';
const FRESH_TOKEN = 'fresh-token';

const props = {
    appLogo: '',
    appName: 'OpenStackID',
    countries: [],
    csrfToken: PAGE_TOKEN,
    languages: [],
    menuConfig: [],
    passwordPolicy: {min_length: 8, max_length: 64, shape_pattern: '.*', allowed_special_characters: '.', shape_warning: ''},
    initialValues: {
        id: 1, first_name: 'Ana', last_name: 'Perez', email: 'ana@example.com', second_email: '', third_email: '',
        post_code: '1824', bio: '', statement_of_interest: '', has_password_set: true, groups: [],
    },
};

const tokenOf = (req) => req.headers['X-CSRF-TOKEN'];
const lastDelete = () => requests.filter((r) => r.method === 'DELETE').pop();
const putTo = (suffix) => requests.filter((r) => r.method === 'PUT' && r.url.endsWith(suffix));

beforeAll(() => {
    Object.assign(window, {
        SAVE_PROFILE_ENDPOINT: '/admin/api/v1/users/me',
        SAVE_PIC_ENDPOINT: '/admin/api/v1/users/me/pic',
        REVOKE_ACCESS_TOKENS_ENDPOINT: '/admin/api/v1/users/me/tokens/@value?hint=%40hint',
        REVOKE_ALL_TOKENS_ENDPOINT: '/admin/api/v1/users/me/tokens',
        GET_USER_ACTIONS_ENDPOINT: '/admin/api/v1/users/me/actions',
        GET_USER_ACCESS_TOKENS_ENDPOINT: '/admin/api/v1/access-tokens',
    });
});

beforeEach(() => {
    reset();
    window.CSFR_TOKEN = PAGE_TOKEN;
});

describe('ProfilePage CSRF token', () => {
    it('sends the page token when a single access token is revoked', async () => {
        render(<ProfilePage {...props}/>);

        fireEvent.click(screen.getByText('revoke-token'));

        await waitFor(() => expect(lastDelete()).toBeDefined());
        expect(lastDelete().url).toContain('/users/me/tokens/token-value');
        expect(tokenOf(lastDelete())).toBe(PAGE_TOKEN);
    });

    it('sends the page token when every other device is signed out', async () => {
        render(<ProfilePage {...props}/>);

        fireEvent.click(screen.getByText('Sign Out All Other Devices'));

        await waitFor(() => expect(lastDelete()).toBeDefined());
        expect(lastDelete().url).toBe('/admin/api/v1/users/me/tokens');
        expect(tokenOf(lastDelete())).toBe(PAGE_TOKEN);
    });

    it('switches to the token the server returns after a password change', async () => {
        // the password change rotated the session: PUT users/me hands the new token back
        respondWith((req) => (req.method === 'PUT' && req.url.endsWith('/users/me')) ? {csrf_token: FRESH_TOKEN} : {});
        render(<ProfilePage {...props}/>);

        fireEvent.click(screen.getByText('pick-pic'));
        fireEvent.click(screen.getByText('set-password'));
        fireEvent.click(screen.getByText('Save'));

        // the picture upload of the same save() already rides on the new token
        await waitFor(() => expect(putTo('/users/me/pic')).toHaveLength(1));
        expect(tokenOf(putTo('/users/me')[0])).toBe(PAGE_TOKEN);
        expect(tokenOf(putTo('/users/me/pic')[0])).toBe(FRESH_TOKEN);
        // the 2FA and recovery code actions read the global
        await waitFor(() => expect(window.CSFR_TOKEN).toBe(FRESH_TOKEN));

        // and so does every later call on the page
        fireEvent.click(screen.getByText('Sign Out All Other Devices'));
        await waitFor(() => expect(lastDelete()).toBeDefined());
        expect(tokenOf(lastDelete())).toBe(FRESH_TOKEN);

        fireEvent.click(screen.getByText('revoke-token'));
        await waitFor(() => expect(requests.filter((r) => r.method === 'DELETE')).toHaveLength(2));
        expect(tokenOf(lastDelete())).toBe(FRESH_TOKEN);
    });

    it('keeps the page token when the save did not rotate it', async () => {
        render(<ProfilePage {...props}/>);

        fireEvent.click(screen.getByText('Save'));
        await waitFor(() => expect(putTo('/users/me')).toHaveLength(1));

        fireEvent.click(screen.getByText('Sign Out All Other Devices'));
        await waitFor(() => expect(lastDelete()).toBeDefined());
        expect(tokenOf(lastDelete())).toBe(PAGE_TOKEN);
        expect(window.CSFR_TOKEN).toBe(PAGE_TOKEN);
    });
});

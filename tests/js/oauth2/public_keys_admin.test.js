import React from 'react';
import {render, screen, fireEvent, waitFor} from '@testing-library/react';
import Swal from 'sweetalert2';
import http from 'superagent';
import PublicKeysAdmin from '../../../resources/js/oauth2/profile/edit_client/components/public_keys_admin';

jest.mock('sweetalert2', () => jest.fn());
jest.mock('superagent', () => ({get: jest.fn(), post: jest.fn(), put: jest.fn(), delete: jest.fn()}));
jest.mock('@wojtekmaj/react-daterange-picker', () => () => null);

const publicKey = (id, active) => ({id, kid: `key-${id}`, usage: 'sig', type: 'RSA', sha_256: `SHA-${id}`, active});

const request = (send) => {
    const req = {};
    req.set = jest.fn(() => req);
    req.send = jest.fn(() => req);
    req.timeout = jest.fn(send);
    return req;
};

const replyWith = (method, body) => {
    const req = request(() => Promise.resolve({body}));
    http[method].mockReturnValueOnce(req);
    return req;
};

const renderKeys = () => render(
    <PublicKeysAdmin
        clientId={5}
        initialValues={{kid: 'key-2', type: 'RSA', usage: 'sig', alg: 'RS256', pem_content: 'PEM', active: true}}
        supportedSigningAlgorithms={['RS256']}
        supportedJSONWebKeyTypes={['RSA']}
    />
);

describe('PublicKeysAdmin', () => {
    beforeEach(() => {
        jest.resetAllMocks();
        jest.spyOn(console, 'log').mockImplementation(() => {});
        window.CSFR_TOKEN = 'csrf';
        window.GET_PUBLIC_KEYS_ENDPOINT = 'https://idp.test/clients/@client_id/public_keys';
        window.ADD_PUBLIC_KEY_ENDPOINT = 'https://idp.test/clients/@client_id/public_keys';
        window.UPDATE_PUBLIC_KEY_ENDPOINT = 'https://idp.test/clients/@client_id/public_keys/@public_key_id';
    });

    it.each([
        ['activates an inactive key', false, 'Activate key-1', 'Deactivate key-1'],
        ['deactivates an active key', true, 'Deactivate key-1', 'Activate key-1'],
    ])('%s and refreshes the list', async (_, active, button, buttonAfter) => {
        replyWith('get', {data: [publicKey(1, active)]});
        const put = replyWith('put', publicKey(1, !active));
        replyWith('get', {data: [publicKey(1, !active)]});

        renderKeys();
        fireEvent.click(await screen.findByRole('button', {name: button}));

        expect(await screen.findByRole('button', {name: buttonAfter})).toBeInTheDocument();
        expect(http.put).toHaveBeenCalledWith('https://idp.test/clients/5/public_keys/1');
        expect(put.send).toHaveBeenCalledWith({id: 1, active: !active});
        expect(put.set).toHaveBeenCalledWith({'X-CSRF-TOKEN': 'csrf'});
    });

    it('keeps the key as it was when the request fails', async () => {
        replyWith('get', {data: [publicKey(1, false)]});
        http.put.mockReturnValueOnce(request(() => Promise.reject({status: 500})));

        renderKeys();
        fireEvent.click(await screen.findByRole('button', {name: 'Activate key-1'}));

        await waitFor(() => expect(Swal).toHaveBeenCalledWith('Something went wrong!', null, 'error'));
        expect(screen.getByRole('button', {name: 'Activate key-1'})).toBeInTheDocument();
    });

    it('says that the key was changed when only the refresh of the list fails', async () => {
        replyWith('get', {data: [publicKey(1, true)]});
        replyWith('put', publicKey(1, false));
        http.get.mockReturnValueOnce(request(() => Promise.reject({status: 500})));

        renderKeys();
        fireEvent.click(await screen.findByRole('button', {name: 'Deactivate key-1'}));

        await waitFor(() => expect(Swal).toHaveBeenCalledWith(
            'Public key deactivated', expect.stringContaining('could not be refreshed'), 'warning'));
        expect(Swal).toHaveBeenCalledTimes(1);
    });

    it('says that the key was added when only the refresh of the list fails', async () => {
        replyWith('get', {data: []});
        replyWith('post', publicKey(2, true));
        http.get.mockReturnValueOnce(request(() => Promise.reject({status: 500})));

        renderKeys();
        fireEvent.click(await screen.findByRole('button', {name: 'Add Public Key'}));
        fireEvent.click(screen.getByRole('button', {name: 'Save changes'}));

        await waitFor(() => expect(Swal).toHaveBeenCalledWith(
            'Public key added', expect.stringContaining('could not be refreshed'), 'warning'));
        expect(Swal).toHaveBeenCalledTimes(1);
    });

    it.each([
        ['says so when the key was saved as inactive', false, 'Public key added as inactive', 'warning'],
        ['confirms when the key was saved as active', true, 'Public key added', 'success'],
    ])('%s and shows it in the list', async (_, savedActive, title, type) => {
        replyWith('get', {data: [publicKey(1, true)]});
        replyWith('post', publicKey(2, savedActive));
        replyWith('get', {data: [publicKey(1, true), publicKey(2, savedActive)]});

        renderKeys();
        fireEvent.click(await screen.findByRole('button', {name: 'Add Public Key'}));
        fireEvent.click(screen.getByRole('button', {name: 'Save changes'}));

        await waitFor(() => expect(Swal).toHaveBeenCalledWith(title, expect.any(String), type));
        expect(await screen.findByText('SHA-2')).toBeInTheDocument();
    });
});

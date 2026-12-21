import {deleteRawRequest, getRawRequest, putFile, putRawRequest} from "../../base_actions";
import moment from "moment";

export const PAGE_SIZE = 10;

const parseFilter = (filters) => {
    if (!filters || Object.keys(filters).length === 0 || !filters.value) return [];

    const filter = [];

    switch (filters.operatorValue) {
        case 'contains':
        case 'startsWith':
        case 'endsWith':
            filter.push(`${filters.columnField}=@${filters.value}`);
            break;
        case 'isEmpty':
            filter.push(`${filters.columnField}==''`);
            break;
        case 'isNotEmpty':
            filter.push(`${filters.columnField}>=''`);
            break;
        case 'equals':
            filter.push(`${filters.columnField}==${filters.value}`);
            break;
        case 'after':
            filter.push(`${filters.columnField}>${filters.value}`);
            break;
        case 'before':
            filter.push(`${filters.columnField}<${filters.value}`);
            break;
    }
    return filter;
}

export const getUserActions = async (page = 1, order = 'created_at', orderDir = 'desc', filters = {}, userId) => {
    const params = {
        page: page,
        per_page: PAGE_SIZE,
    };

    const filter = parseFilter(filters);
    filter.push(`owner_id==${userId}`)

    if (filter.length > 0) {
        params['filter[]'] = filter;
    }

    // order
    if (order != null && orderDir != null) {
        const orderDirSign = (orderDir === 'asc') ? '+' : '-';
        params['order'] = `${orderDirSign}${order}`;
    }

    const {response} = await getRawRequest(window.GET_USER_ACTIONS_ENDPOINT)(params);
    return response;
}

// revokes every access token and refresh token the user holds.
// The server answers 204 when it did it: the server admin middleware answers a denial as a 200 with an
// error body, which is not a success
export const revokeAllUserTokens = async (token) => {
    const result = await deleteRawRequest(window.REVOKE_ALL_USER_TOKENS_ENDPOINT)({'X-CSRF-TOKEN': token});
    if (result.status !== 204) {
        const message = (result.response && result.response.error) || 'The tokens were not revoked.';
        throw new Error(message);
    }
    return result;
}

export const fetchGroups = async (url, query) => {
    const params = {
        page: 1,
        per_page: 10,
    };
    const filter = [];
    filter.push(`name=@${query}`);
    filter.push(`slug=@${query}`);
    filter.push(`active==1`);
    params['filter[]'] = filter;
    params['order'] = 'name,slug';

    const {response} = await getRawRequest(url)(params);
    return response.data;
}

/**
 * @param twoFactorBaseline the 2FA flag the form was last loaded/saved with: the flag is sent
 *                          only when the admin changed it (see normalizeEntity)
 * @returns the saved user as returned by the server
 */
export const save = async (entity, pic, token, twoFactorBaseline) => {
    return putRawRequest(window.SAVE_PROFILE_ENDPOINT)(normalizeEntity(entity, twoFactorBaseline), {} ,{'X-CSRF-TOKEN': token})
        .then(({response}) => {
                // the saved user (admin serializer), so the form can pick up the 2FA state the
                // server computed: the enforcement depends on the groups saved with this request
                if (pic) {
                    // an administrator who changed their own password got a rotated session: the
                    // response carries the new CSRF token (see profile/actions save)
                    const fresh = response?.csrf_token || token;
                    return putFile(window.SAVE_PIC_ENDPOINT)(pic, 'pic', {}, {'X-CSRF-TOKEN': fresh}).then(() => response);
                }
                return response;
            }
        );
}

export const normalizeEntity = (entity, twoFactorBaseline) => {

    entity.public_profile_show_photo = entity.public_profile_show_photo ? 1 : 0;
    entity.public_profile_show_fullname = entity.public_profile_show_fullname ? 1 : 0;
    entity.public_profile_show_email = entity.public_profile_show_email ? 1 : 0;
    entity.public_profile_allow_chat_with_me = entity.public_profile_allow_chat_with_me ? 1 : 0;
    entity.active = entity.active ? 1 : 0;
    entity.email_verified = entity.email_verified ? 1 : 0;
    // 1/0 like the other checkboxes, but only when the admin changed the box during this
    // form session: a stale form (2FA turned on by the user after the page loaded) must not
    // send the old value on an unrelated save, the server would disable 2FA. The rest of
    // the 2FA state is read only.
    if (!!entity.two_factor_enabled === !!twoFactorBaseline)
        delete entity.two_factor_enabled;
    else
        entity.two_factor_enabled = entity.two_factor_enabled ? 1 : 0;
    delete entity.two_factor_enforced;
    delete entity.two_factor_enforced_at;
    delete entity.two_factor_method;
    entity.post_code = entity.post_code.toString();

    if (entity.birthday) {
        entity.birthday = moment(`${entity.birthday} 12:00`).unix();
    }

    entity['groups[]'] = entity.groups.map(id=> parseInt(id));

    return entity;
}
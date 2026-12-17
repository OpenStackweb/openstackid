import React, {useState} from "react";
import LoadingIndicator from "../../../../components/loading_indicator";
import UsersSelector from "../../../../components/users_selector";
import TagsInput, {getTags} from "../../../../components/tags_input";
import {handleErrorResponse} from "../../../../utils";
import {CheckboxFormControl, SimpleTextFormControl} from "./form_controls";
import {useFormik} from 'formik';
import {number, object, ref, string} from 'yup';
import AssignmentIcon from "@material-ui/icons/Assignment";
import CheckCircleIcon from '@material-ui/icons/CheckCircle';
import InfoOutlinedIcon from "@material-ui/icons/InfoOutlined";
import RefreshIcon from "@material-ui/icons/Refresh";
import Swal from "sweetalert2";
import {isValidNativeUri} from "./native_uri_schemes";
import {
    Box,
    Button,
    Divider,
    FormControl,
    FormGroup,
    FormLabel,
    IconButton,
    InputAdornment,
    OutlinedInput,
    TextField,
    Tooltip,
    Typography
} from "@material-ui/core";

import styles from "./common.module.scss";

const OauthPanel = ({
                        appTypes,
                        clientTypes,
                        entity,
                        fetchAdminUsersURL,
                        initialValues,
                        onClientSecretRegenerate,
                        onRefreshTokenChange,
                        onSavePromise
                    }) => {
    const SIMPLE_INPUT_MAX_LENGTH = 255;

    const {application_type, client_type, is_own} = entity;
    const {can_request_refresh_tokens} = initialValues;

    const [loading, setLoading] = useState(false);
    const [copyEventInfo, setCopyEventInfo] = useState({});

    const handleCopyClick = (target, value) => {
        navigator.clipboard.writeText(value).then(() => {
            setCopyEventInfo({...copyEventInfo, [target]: true});
            setTimeout(() => {
                setCopyEventInfo({...copyEventInfo, [target]: false});
            }, 2000);
        });
    }

    const validateRedirectURI = (value) => {
        // native clients: custom app schemes / https / RFC 8252 http loopback, minus the backend
        // deny-list - one shared implementation with the post-logout validator (native_uri_schemes.js).
        if (application_type === appTypes.Native) {
            return isValidNativeUri(value);
        }
        try {
            const url = new URL(value);
            return url.protocol === 'https:' && url.search === '';
        } catch (err) {
            return false;
        }
    }

    const validateAllowedOrigin = (value) => {
        try {
            const url = new URL(value);
            return url.protocol === 'https:' && url.search === '';
        } catch (err) {
            return false;
        }
    }

    const handleRefreshTokenChange = (ev) => {
        formik.handleChange(ev);
        if (onRefreshTokenChange) onRefreshTokenChange(ev.target.checked);
    }

    const buildValidationSchema = () => {
        return object({
            app_name: string("The app name field is required.").required(
                "The app name field is required."
            ),
            app_description: string("The app description field is required.").required(
                "The app description field is required."
            ),
            website: string().max(SIMPLE_INPUT_MAX_LENGTH, ''),
            logo_uri: string().max(SIMPLE_INPUT_MAX_LENGTH, '').nullable(),
            tos_uri: string().max(SIMPLE_INPUT_MAX_LENGTH, '').nullable(),
            policy_uri: string().max(SIMPLE_INPUT_MAX_LENGTH, '').nullable(),
            refresh_token_lifetime: number()
                .transform((value, originalValue) => (originalValue === '' ? null : value))
                .nullable()
                // the input is only shown when refresh tokens are enabled: do not let a hidden
                // invalid value block the save
                .when('use_refresh_token', {
                    is: (value) => !!value,
                    then: (schema) => schema
                        .integer('The refresh token lifetime must be an integer.')
                        .min(0, 'The refresh token lifetime must be greater or equal than 0.'),
                }),
        });
    }

    const formik = useFormik({
        initialValues: initialValues,
        enableReinitialize: true,
        validationSchema: buildValidationSchema(),

        onSubmit: (values) => {
            setLoading(true);
            onSavePromise(values).then(() => {
                setLoading(false);
                Swal("OAuth info saved", "The OAuth section info has been saved successfully", "success");
            }).catch((err) => {
                console.log(err);
                setLoading(false);
                handleErrorResponse(err);
            });
        },
    });

    const handleFormKeyDown = (e) => {
        if ((e.charCode || e.keyCode) === 13) {
            e.preventDefault();
        }
    }

    return (
        <>
            <form
                onSubmit={formik.handleSubmit}
                onKeyDown={handleFormKeyDown}
                method="post"
                encType="multipart/form-data"
                target="_self"
                className={styles.main_container}
            >
                <Typography>Client Credentials</Typography>
                <Divider/>
                <FormGroup>
                    <FormControl variant="outlined" className={styles.form_control}>
                        <FormLabel htmlFor="client_id">
                            <Typography variant="subtitle2" display="inline">CLIENT ID</Typography>
                        </FormLabel>
                        <OutlinedInput
                            id="client_id"
                            name="client_id"
                            type="text"
                            value={formik.values.client_id}
                            onChange={formik.handleChange}
                            className={styles.outline_input}
                            disabled={true}
                            endAdornment={
                                <InputAdornment position="end">
                                    <IconButton
                                        aria-label="copy to clipboard"
                                        onClick={() => handleCopyClick("client_id", formik.values.client_id)}
                                        edge="end"
                                    >
                                        {copyEventInfo.client_id ?
                                            <CheckCircleIcon/> :
                                            <Tooltip title="Click to copy">
                                                <AssignmentIcon/>
                                            </Tooltip>
                                        }
                                    </IconButton>
                                </InputAdornment>
                            }
                        />
                    </FormControl>
                    {
                        client_type === clientTypes.Confidential &&
                        <FormControl variant="outlined" className={styles.form_control}>
                            <FormLabel htmlFor="client_secret">
                                <Typography variant="subtitle2" display="inline">CLIENT SECRET</Typography>
                                {
                                    is_own && <Tooltip title="Regenerate">
                                        <IconButton
                                            aria-label="regenerate"
                                            onClick={onClientSecretRegenerate}
                                            edge="end"
                                            size="small"
                                        >
                                            <RefreshIcon/>
                                        </IconButton>
                                    </Tooltip>
                                }
                            </FormLabel>
                            <OutlinedInput
                                id="client_secret"
                                name="client_secret"
                                type="text"
                                value={formik.values.client_secret}
                                onChange={formik.handleChange}
                                className={styles.outline_input}
                                disabled={true}
                                endAdornment={
                                    <InputAdornment position="end">
                                        <IconButton
                                            aria-label="copy to clipboard"
                                            onClick={() => handleCopyClick("client_secret", formik.values.client_secret)}
                                            edge="end"
                                        >
                                            {copyEventInfo.client_secret ?
                                                <CheckCircleIcon/> :
                                                <Tooltip title="Click to copy">
                                                    <AssignmentIcon/>
                                                </Tooltip>
                                            }
                                        </IconButton>
                                    </InputAdornment>
                                }
                            />
                        </FormControl>
                    }
                    {
                        can_request_refresh_tokens &&
                        <>
                            <Box component="div" whiteSpace="nowrap" height="20px"/>
                            <Typography>Client Settings</Typography>
                            <CheckboxFormControl
                                id="use_refresh_token"
                                title="Use Refresh Tokens"
                                tooltip=""
                                value={formik.values.use_refresh_token}
                                onChange={handleRefreshTokenChange}
                            />
                            <CheckboxFormControl
                                id="rotate_refresh_token"
                                title="Use Rotate Refresh Token Policy"
                                tooltip=""
                                value={formik.values.rotate_refresh_token}
                                onChange={formik.handleChange}
                            />
                            {
                                formik.values.use_refresh_token &&
                                <SimpleTextFormControl
                                    id="refresh_token_lifetime"
                                    title="Refresh Token Lifetime (Seconds, optional)"
                                    tooltip="Overrides the server default refresh token lifetime for refresh tokens issued to this client after you save. Tokens already issued keep their lifetime: revoke them in the Refresh Tokens list to apply the new value to all of them. Leave empty to use the server default. 0 means the refresh token never expires. A value greater than 0 must not be shorter than the server access token lifetime (3600 seconds by default). When the server sets a finite refresh token lifetime, only server administrators can set 0 or a longer value."
                                    type="number"
                                    value={formik.values.refresh_token_lifetime ?? ''}
                                    touched={formik.touched.refresh_token_lifetime}
                                    errors={formik.errors.refresh_token_lifetime}
                                    onChange={formik.handleChange}
                                />
                            }
                        </>
                    }
                </FormGroup>
                <Box component="div" whiteSpace="nowrap" height="20px"/>
                <Typography>Client Data</Typography>
                <Divider/>
                <FormGroup>
                    <SimpleTextFormControl
                        id="app_name"
                        title="Application Name"
                        tooltip=""
                        value={formik.values.app_name ?? ''}
                        touched={formik.touched.app_name}
                        errors={formik.errors.app_name}
                        onChange={formik.handleChange}
                    />
                    <FormControl variant="outlined" className={styles.form_control}>
                        <FormLabel htmlFor="app_description">
                            <Typography variant="subtitle2">Application Description</Typography>
                        </FormLabel>
                        <TextField
                            id="app_description"
                            name="app_description"
                            variant="outlined"
                            fullWidth
                            multiline
                            minRows={5}
                            maxRows={5}
                            size="small"
                            autoFocus={true}
                            value={formik.values.app_description}
                            onChange={formik.handleChange}
                            error={
                                formik.touched.app_description &&
                                Boolean(formik.errors.app_description)
                            }
                            helperText={
                                formik.touched.app_description && formik.errors.app_description
                            }
                        />
                    </FormControl>
                    <FormControl variant="outlined" className={styles.form_control}>
                        <FormLabel htmlFor="admin_users">
                            <Typography variant="subtitle2" display="inline">Admin Users</Typography>&nbsp;
                            <Tooltip title="Choose which users would be administrator of this application.">
                                <InfoOutlinedIcon fontSize="small"/>
                            </Tooltip>
                        </FormLabel>
                        <UsersSelector
                            id="admin_users"
                            name="admin_users"
                            fetchUsersURL={fetchAdminUsersURL}
                            initialValue={formik.values.admin_users}
                            onChange={formik.handleChange}
                            disabled={!is_own}
                            tooltip={!is_own && "You can not edit admin users because your are not the application owner."}
                        />
                    </FormControl>
                    <SimpleTextFormControl
                        id="website"
                        title="Application Web Site Url (optional)"
                        tooltip="Client home page URL."
                        type="url"
                        maxLength={SIMPLE_INPUT_MAX_LENGTH}
                        value={formik.values.website ?? ''}
                        touched={formik.touched.website}
                        errors={formik.errors.website}
                        onChange={formik.handleChange}
                    />
                    <SimpleTextFormControl
                        id="logo_uri"
                        title="Application Logo Url (optional)"
                        tooltip="URL that references a logo for the Client application."
                        type="url"
                        maxLength={SIMPLE_INPUT_MAX_LENGTH}
                        value={formik.values.logo_uri ?? ''}
                        touched={formik.touched.logo_uri}
                        errors={formik.errors.logo_uri}
                        onChange={formik.handleChange}
                    />
                    <SimpleTextFormControl
                        id="tos_uri"
                        title="Application Term of Service Url (optional)"
                        tooltip="URL that the Relying Party Client provides to the End-User to read about the Relying Party's terms of service."
                        type="url"
                        maxLength={SIMPLE_INPUT_MAX_LENGTH}
                        value={formik.values.tos_uri ?? ''}
                        touched={formik.touched.tos_uri}
                        errors={formik.errors.tos_uri}
                        onChange={formik.handleChange}
                    />
                    <SimpleTextFormControl
                        id="policy_uri"
                        title="Application Policy Url (optional)"
                        tooltip="URL that the Relying Party Client provides to the End-User to read about the how the profile data will be used."
                        type="url"
                        maxLength={SIMPLE_INPUT_MAX_LENGTH}
                        value={formik.values.policy_uri ?? ''}
                        touched={formik.touched.policy_uri}
                        errors={formik.errors.policy_uri}
                        onChange={formik.handleChange}
                    />
                    <FormControl variant="outlined" className={styles.form_control}>
                        <FormLabel htmlFor="contacts">
                            <Typography variant="subtitle2" display="inline">Contact Emails
                                (optional)</Typography>&nbsp;
                            <Tooltip title="e-mail addresses of people responsible for this Client.">
                                <InfoOutlinedIcon fontSize="small"/>
                            </Tooltip>
                        </FormLabel>
                        <TagsInput
                            id="contacts"
                            name="contacts"
                            fullWidth
                            size="small"
                            variant="outlined"
                            type="email"
                            onChange={formik.handleChange}
                            tags={getTags(formik.values.contacts)}
                        />
                    </FormControl>
                    {
                        application_type !== appTypes.Service &&
                        <FormControl variant="outlined" className={styles.form_control}>
                            <FormLabel htmlFor="redirect_uris">
                                <Typography variant="subtitle2" display="inline">Allowed Redirection Uris
                                    (optional)</Typography>&nbsp;
                                <Tooltip title="Redirection URI values used by the Client.">
                                    <InfoOutlinedIcon fontSize="small"/>
                                </Tooltip>
                            </FormLabel>
                            <TagsInput
                                id="redirect_uris"
                                name="redirect_uris"
                                fullWidth
                                size="small"
                                variant="outlined"
                                onChange={formik.handleChange}
                                tags={getTags(formik.values.redirect_uris)}
                                isValid={validateRedirectURI}
                            />
                        </FormControl>
                    }
                    {
                        application_type === appTypes.JSClient &&
                        <FormControl variant="outlined" className={styles.form_control}>
                            <FormLabel htmlFor="allowed_origins">
                                <Typography variant="subtitle2" display="inline">Allowed javascript origins
                                    (optional)</Typography>&nbsp;
                                <Tooltip title="Allowed js origin URI values used by the Client.">
                                    <InfoOutlinedIcon fontSize="small"/>
                                </Tooltip>
                            </FormLabel>
                            <TagsInput
                                id="allowed_origins"
                                name="allowed_origins"
                                fullWidth
                                size="small"
                                variant="outlined"
                                type="url"
                                onChange={formik.handleChange}
                                tags={getTags(formik.values.allowed_origins)}
                                isValid={validateAllowedOrigin}
                            />
                        </FormControl>
                    }
                    <FormControl variant="outlined" className={styles.form_control}>
                        <Button
                            variant="contained"
                            disableElevation
                            color="primary"
                            className={styles.button}
                            type="submit"
                        >
                            Save
                        </Button>
                    </FormControl>
                </FormGroup>
                <input type="hidden" value={formik.values.application_type} id="application_type"
                       name="application_type"/>
            </form>
            <LoadingIndicator open={loading}/>
        </>
    );
}

export default OauthPanel;
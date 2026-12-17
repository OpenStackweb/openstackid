import {
    normalizeEntity,
    ClientEntitySection,
} from "oauth2/profile/edit_client/actions";

// the OAUTH section is what the console edit page saves; refresh_token_lifetime has three states that
// must stay apart on the wire: a number (override, 0 = never expires), null (inherit the server
// default) and an absent key (leave the stored override untouched)
describe("normalizeEntity - ClientEntitySection.OAUTH refresh_token_lifetime", () => {
    beforeEach(() => {
        window.CLIENT_TYPES = {Public: "PUBLIC", Confidential: "CONFIDENTIAL"};
        window.APP_TYPES = {};
    });

    const normalize = (overrides) =>
        normalizeEntity(
            {
                application_type: "WEB_APPLICATION",
                client_type: "CONFIDENTIAL",
                use_refresh_token: true,
                ...overrides,
            },
            ClientEntitySection.OAUTH
        );

    it("keeps 0 (never expires) as the number 0, not as inherit", () => {
        expect(normalize({refresh_token_lifetime: "0"}).refresh_token_lifetime).toBe(0);
        expect(normalize({refresh_token_lifetime: 0}).refresh_token_lifetime).toBe(0);
    });

    it("sends null (inherit the server default) for an empty or missing value", () => {
        expect(normalize({refresh_token_lifetime: ""}).refresh_token_lifetime).toBeNull();
        expect(normalize({refresh_token_lifetime: null}).refresh_token_lifetime).toBeNull();
        expect(normalize({refresh_token_lifetime: undefined}).refresh_token_lifetime).toBeNull();
    });

    it("sends a positive value as a number", () => {
        expect(normalize({refresh_token_lifetime: "3600"}).refresh_token_lifetime).toBe(3600);
        expect(normalize({refresh_token_lifetime: 3600}).refresh_token_lifetime).toBe(3600);
    });

    it("leaves the key out while refresh tokens are disabled, so the stored override is untouched", () => {
        const norm = normalize({use_refresh_token: false, refresh_token_lifetime: 5});
        expect(norm).not.toHaveProperty("refresh_token_lifetime");
        expect(norm.use_refresh_token).toBe(0);
    });
});

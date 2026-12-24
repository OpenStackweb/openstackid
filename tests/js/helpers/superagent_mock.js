// A superagent stand-in that records what each page action puts on the wire, so a component test
// can assert the X-CSRF-TOKEN header of the request a click ends up sending.
// Use it from a test file as: jest.mock('superagent', () => require('../helpers/superagent_mock').superagent);

const requests = [];
let responder = () => ({});
let statuser = null;

const build = (method) => (url) => {
    const req = {method, url: String(url), headers: {}, body: undefined, files: {}};
    requests.push(req);
    const chain = {
        set: (h) => { Object.assign(req.headers, h); return chain; },
        send: (b) => { req.body = b; return chain; },
        field: () => chain,
        attach: (k, f) => { req.files[k] = f; return chain; },
        // by default a DELETE that worked answers 204, the rest 200
        timeout: () => Promise.resolve({
            body: responder(req),
            status: statuser ? statuser(req) : (method === 'DELETE' ? 204 : 200),
        }),
    };
    return chain;
};

module.exports = {
    superagent: {get: build('GET'), post: build('POST'), put: build('PUT'), delete: build('DELETE')},
    requests,
    // fn(req) => the JSON body the server answers with
    respondWith: (fn) => { responder = fn; },
    // fn(req) => the HTTP status the server answers with
    respondWithStatus: (fn) => { statuser = fn; },
    reset: () => { requests.length = 0; responder = () => ({}); statuser = null; },
};

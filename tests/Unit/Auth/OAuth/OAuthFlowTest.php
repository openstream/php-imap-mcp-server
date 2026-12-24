<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Auth\OAuth;

use Cartwright\ImapMcp\Application;
use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Auth\Lockout;
use Cartwright\ImapMcp\Auth\OAuth\AccessTokenAuthenticator;
use Cartwright\ImapMcp\Auth\OAuth\AuthorizeEndpoint;
use Cartwright\ImapMcp\Auth\OAuth\Claims;
use Cartwright\ImapMcp\Auth\OAuth\ClientSecret;
use Cartwright\ImapMcp\Auth\OAuth\CredentialVerifier;
use Cartwright\ImapMcp\Auth\OAuth\IdStore;
use Cartwright\ImapMcp\Auth\OAuth\LoginPage;
use Cartwright\ImapMcp\Auth\OAuth\Metadata;
use Cartwright\ImapMcp\Auth\OAuth\OAuthClient;
use Cartwright\ImapMcp\Auth\OAuth\OAuthSettings;
use Cartwright\ImapMcp\Auth\OAuth\Sealer;
use Cartwright\ImapMcp\Auth\OAuth\TokenEndpoint;
use Cartwright\ImapMcp\Auth\OAuth\TokenIssuer;
use Cartwright\ImapMcp\Config\Config;
use Cartwright\ImapMcp\Http\Request;
use Cartwright\ImapMcp\Http\Response;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\MemoryAuditLogger;
use Cartwright\ImapMcp\Tests\Support\TestConfig;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The whole OAuth flow through Application, as a client and a browser would use it (SPEC.md 7; MCP
 * authorization; OAuth 2.1). See docs/oauth-checklist.md for the requirement each test covers.
 */
#[CoversClass(Application::class)]
#[CoversClass(AuthorizeEndpoint::class)]
#[CoversClass(TokenEndpoint::class)]
#[CoversClass(TokenIssuer::class)]
#[CoversClass(AccessTokenAuthenticator::class)]
#[CoversClass(CredentialVerifier::class)]
#[CoversClass(Metadata::class)]
#[CoversClass(LoginPage::class)]
#[CoversClass(OAuthSettings::class)]
#[CoversClass(OAuthClient::class)]
#[CoversClass(Claims::class)]
#[CoversClass(Sealer::class)]
#[CoversClass(IdStore::class)]
final class OAuthFlowTest extends TestCase
{
    private const SERVER_IP = '203.0.113.10';
    private const BROWSER_IP = '198.51.100.20';
    /** The origin of TestConfig::RESOURCE, which the login form's POST carries. */
    private const OWN_ORIGIN = 'https://example.com';

    private TempDirectory $dir;
    private MemoryAuditLogger $audit;
    private string $password = TestConfig::PASSWORD;
    private bool $imapDown = false;
    /** Used by app() when no config is passed. */
    private ?Config $config = null;
    /** @var list<Account> accounts the mailbox factory was called with */
    private array $accounts = [];

    protected function setUp(): void
    {
        $this->dir = new TempDirectory();
        $this->audit = new MemoryAuditLogger();
    }

    protected function tearDown(): void
    {
        $this->dir->remove();
    }

    // ---- the happy path ----

    public function testLoginTokenExchangeAndMcpCall(): void
    {
        $pkce = TestConfig::pkce();
        $page = $this->app()->handle($this->get('/mcp/authorize', $this->authorizeQuery($pkce)));

        self::assertSame(200, $page->status);
        self::assertStringContainsString('<strong>Claude</strong>', $page->body);
        self::assertStringContainsString('client.example', $page->body, 'the redirect host is shown');
        self::assertStringContainsString("frame-ancestors 'none'", $page->headers['Content-Security-Policy']);
        self::assertStringContainsString('https://client.example', $page->headers['Content-Security-Policy']);
        self::assertSame('DENY', $page->headers['X-Frame-Options']);
        self::assertStringContainsString('HttpOnly', $page->headers['Set-Cookie']);
        self::assertStringContainsString('Secure', $page->headers['Set-Cookie']);
        self::assertStringContainsString('Path=/mcp/;', $page->headers['Set-Cookie'], 'not sent to the whole site');

        $redirect = $this->submitLogin($page);
        self::assertSame(302, $redirect->status);
        $location = $redirect->headers['Location'];
        self::assertStringStartsWith(TestConfig::REDIRECT . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        self::assertSame('xyz', $params['state']);
        self::assertSame(TestConfig::ISSUER, $params['iss'], 'RFC 9207');
        self::assertIsString($params['code']);
        self::assertStringStartsWith('pim_ac_', $params['code']);
        self::assertStringNotContainsString(TestConfig::PASSWORD, $location);
        self::assertStringContainsString('Max-Age=0', $redirect->headers['Set-Cookie'], 'the login cookie is cleared');

        $tokens = $this->exchange($params['code'], $pkce['verifier']);
        self::assertSame(200, $tokens['status']);
        self::assertSame('Bearer', $tokens['body']['token_type']);
        self::assertSame(3600, $tokens['body']['expires_in']);
        self::assertSame('mail', $tokens['body']['scope']);
        self::assertStringStartsWith('pim_at_', $tokens['body']['access_token']);
        self::assertStringStartsWith('pim_rt_', $tokens['body']['refresh_token']);

        $this->accounts = [];
        $list = $this->app()->handle($this->mcp($tokens['body']['access_token']));
        self::assertSame(200, $list->status, $list->body);
        self::assertStringContainsString('"name":"search_emails"', $list->body);
        $account = $this->firstAccount();
        self::assertSame(TestConfig::EMAIL, $account->email);
        self::assertSame(TestConfig::PASSWORD, $account->password());
        self::assertSame('imap.example.com', $account->imapHost);

        self::assertCount(1, $this->audit->events('oauth_login'));
        self::assertCount(1, $this->audit->events('oauth_token'));
        self::assertStringNotContainsString(
            TestConfig::PASSWORD,
            serialize($this->audit->records->getArrayCopy()),
            'passwords never reach the audit log',
        );
    }

    public function testPublicClientUsesPkceWithoutSecret(): void
    {
        $pkce = TestConfig::pkce();
        $query = ['client_id' => TestConfig::PUBLIC_CLIENT, 'redirect_uri' => TestConfig::PUBLIC_REDIRECT];
        $code = $this->loginForCode($pkce, $query);

        $tokens = $this->exchange($code, $pkce['verifier'], [
            'client_id' => TestConfig::PUBLIC_CLIENT,
            'redirect_uri' => TestConfig::PUBLIC_REDIRECT,
        ], null);

        self::assertSame(200, $tokens['status'], json_encode($tokens['body'], JSON_THROW_ON_ERROR));
    }

    /**
     * claude.ai sends the canonical MCP URL as resource (no trailing slash) on every request
     * (claude.com/docs/connectors/building/authentication), and may send the secret in the form body.
     */
    public function testCanonicalResourceWithoutTrailingSlashAndSecretInTheBody(): void
    {
        $pkce = TestConfig::pkce();
        $code = $this->loginForCode($pkce, ['resource' => TestConfig::ISSUER]);

        $tokens = $this->exchange($code, $pkce['verifier'], [
            'resource' => TestConfig::ISSUER,
            'client_id' => TestConfig::CLIENT,
            'client_secret' => TestConfig::CLIENT_SECRET,
        ], null);
        self::assertSame(200, $tokens['status'], json_encode($tokens['body'], JSON_THROW_ON_ERROR));

        $refresh = $this->refresh((string) $tokens['body']['refresh_token'], ['resource' => TestConfig::ISSUER]);
        self::assertSame(200, $refresh['status']);
        self::assertSame(200, $this->app()->handle($this->mcp((string) $refresh['body']['access_token']))->status);
    }

    // ---- refresh ----

    public function testRefreshRotatesTokens(): void
    {
        $first = $this->tokens();

        $second = $this->refresh($first['refresh_token']);

        self::assertSame(200, $second['status']);
        self::assertNotSame($first['refresh_token'], $second['body']['refresh_token']);
        self::assertSame(200, $this->app()->handle($this->mcp($second['body']['access_token']))->status);
        // The new refresh token works again (the grant is extended on every use).
        self::assertSame(200, $this->refresh($second['body']['refresh_token'])['status']);
    }

    public function testReusedRefreshTokenRevokesTheWholeGrant(): void
    {
        $first = $this->tokens();
        $second = $this->refresh($first['refresh_token']);

        $reuse = $this->refresh($first['refresh_token']);

        self::assertSame(400, $reuse['status']);
        self::assertSame('invalid_grant', $reuse['body']['error']);
        self::assertCount(1, $this->audit->events('oauth_refresh_reuse'));
        self::assertSame('invalid_grant', $this->refresh($second['body']['refresh_token'])['body']['error']);
        $mcp = $this->app()->handle($this->mcp($second['body']['access_token']));
        self::assertSame(401, $mcp->status, 'access tokens of the revoked grant stop working');
        self::assertSame('revoked', $this->audit->events('auth_failed')[0]['reason']);
    }

    public function testChangedMailPasswordEndsTheGrantAtRefresh(): void
    {
        $first = $this->tokens();
        $this->password = 'changed-on-the-mail-server';

        $refresh = $this->refresh($first['refresh_token']);

        self::assertSame('invalid_grant', $refresh['body']['error']);
        self::assertSame(401, $this->app()->handle($this->mcp($first['access_token']))->status);
    }

    public function testUnreachableMailServerDoesNotCostTheRefreshToken(): void
    {
        $first = $this->tokens();
        $this->imapDown = true;

        $down = $this->refresh($first['refresh_token']);
        $this->imapDown = false;
        $retry = $this->refresh($first['refresh_token']);

        self::assertSame(503, $down['status']);
        self::assertSame('temporarily_unavailable', $down['body']['error']);
        self::assertSame(200, $retry['status']);
    }

    public function testRefreshForAnotherResourceOrScopeIsRefused(): void
    {
        $first = $this->tokens();

        $otherResource = $this->refresh($first['refresh_token'], ['resource' => 'https://other.example/mcp/']);
        self::assertSame('invalid_target', $otherResource['body']['error']);
        $otherScope = $this->refresh($first['refresh_token'], ['scope' => 'admin']);
        self::assertSame('invalid_scope', $otherScope['body']['error']);
        $upperCase = $this->refresh($first['refresh_token'], ['resource' => 'HTTPS://EXAMPLE.COM/mcp']);
        self::assertSame(200, $upperCase['status']);
    }

    // ---- authorization code ----

    public function testCodeWorksOnce(): void
    {
        $pkce = TestConfig::pkce();
        $code = $this->loginForCode($pkce);

        self::assertSame(200, $this->exchange($code, $pkce['verifier'])['status']);
        self::assertSame('invalid_grant', $this->exchange($code, $pkce['verifier'])['body']['error']);
    }

    public function testAReusedCodeRevokesTheTokensIssuedFromIt(): void
    {
        // OAuth 2.1 4.1.3: the code leaked; the tokens issued for it are no longer trusted.
        $pkce = TestConfig::pkce();
        $code = $this->loginForCode($pkce);
        $first = $this->exchange($code, $pkce['verifier']);

        self::assertSame('invalid_grant', $this->exchange($code, $pkce['verifier'])['body']['error']);

        self::assertSame(401, $this->app()->handle($this->mcp($first['body']['access_token']))->status);
        self::assertSame('invalid_grant', $this->refresh($first['body']['refresh_token'])['body']['error']);
        self::assertCount(1, $this->audit->events('oauth_code_reuse'));
    }

    public function testWrongVerifierIsRejectedWithoutBurningTheCode(): void
    {
        $pkce = TestConfig::pkce();
        $code = $this->loginForCode($pkce);

        self::assertSame('invalid_grant', $this->exchange($code, TestConfig::pkce()['verifier'])['body']['error']);
        self::assertSame('invalid_request', $this->exchange($code, 'short')['body']['error']);
        self::assertSame(200, $this->exchange($code, $pkce['verifier'])['status']);
    }

    public function testCodeIsBoundToRedirectUriClientAndResource(): void
    {
        $pkce = TestConfig::pkce();
        $code = $this->loginForCode($pkce);

        self::assertSame(
            'invalid_grant',
            $this->exchange($code, $pkce['verifier'], ['redirect_uri' => 'https://client.example/other'])
                ['body']['error'],
        );
        self::assertSame('invalid_grant', $this->exchange($code, $pkce['verifier'], [
            'client_id' => TestConfig::PUBLIC_CLIENT,
            'redirect_uri' => TestConfig::REDIRECT,
        ], null)['body']['error'], 'another client cannot redeem it');
        self::assertSame(
            'invalid_target',
            $this->exchange($code, $pkce['verifier'], ['resource' => 'https://other.example/mcp/'])['body']['error'],
        );
    }

    // ---- client authentication ----

    public function testConfidentialClientMustAuthenticate(): void
    {
        $pkce = TestConfig::pkce();
        $code = $this->loginForCode($pkce);

        $wrong = $this->exchange($code, $pkce['verifier'], [], 'wrong-secret');
        $none = $this->exchange($code, $pkce['verifier'], ['client_id' => TestConfig::CLIENT], null);
        $post = $this->exchange($code, $pkce['verifier'], [
            'client_id' => TestConfig::CLIENT,
            'client_secret' => TestConfig::CLIENT_SECRET,
        ], null);

        self::assertSame(401, $wrong['status']);
        self::assertSame('invalid_client', $wrong['body']['error']);
        self::assertSame('Basic realm="php-imap-mcp"', $wrong['headers']['WWW-Authenticate']);
        self::assertSame(401, $none['status']);
        self::assertSame(200, $post['status'], 'client_secret_post works too');
    }

    // ---- the authorization request ----

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function unsafeToRedirect(): iterable
    {
        yield 'unknown client' => [['client_id' => 'evil']];
        yield 'unregistered redirect URI' => [['redirect_uri' => 'https://evil.example/callback']];
        yield 'redirect URI with extra path' => [['redirect_uri' => TestConfig::REDIRECT . '/x']];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('unsafeToRedirect')]
    public function testErrorsBeforeTheRedirectUriIsTrustedAreShownNotRedirected(array $override): void
    {
        $query = $override + $this->authorizeQuery(TestConfig::pkce());
        $response = $this->app()->handle($this->get('/mcp/authorize', $query));

        self::assertSame(400, $response->status);
        self::assertArrayNotHasKey('Location', $response->headers);
    }

    /**
     * @return iterable<string, array{array<string, string|null>, string}>
     */
    public static function badRequests(): iterable
    {
        yield 'no PKCE' => [['code_challenge' => null, 'code_challenge_method' => null], 'invalid_request'];
        yield 'plain PKCE' => [['code_challenge_method' => 'plain'], 'invalid_request'];
        yield 'implicit flow' => [['response_type' => 'token'], 'unsupported_response_type'];
        yield 'another resource' => [['resource' => 'https://other.example/mcp/'], 'invalid_target'];
        yield 'unknown scope' => [['scope' => 'mail admin'], 'invalid_scope'];
    }

    /**
     * @param array<string, string|null> $override
     */
    #[DataProvider('badRequests')]
    public function testInvalidRequestsAreRedirectedWithAnError(array $override, string $error): void
    {
        $query = array_filter(
            $override + $this->authorizeQuery(TestConfig::pkce()),
            static fn (?string $v): bool => $v !== null,
        );

        $response = $this->app()->handle($this->get('/mcp/authorize', $query));

        self::assertSame(302, $response->status);
        parse_str((string) parse_url($response->headers['Location'], PHP_URL_QUERY), $params);
        self::assertSame($error, $params['error']);
        self::assertSame('xyz', $params['state']);
        self::assertSame(TestConfig::ISSUER, $params['iss']);
    }

    public function testRepeatedParametersAreRejected(): void
    {
        $query = http_build_query($this->authorizeQuery(TestConfig::pkce())) . '&client_id=claude';

        self::assertSame(400, $this->app()->handle($this->get('/mcp/authorize', [], $query))->status);
    }

    // ---- the login form ----

    public function testWrongPasswordShowsTheFormAgainAndRepeatedFailuresLockOut(): void
    {
        $config = TestConfig::config(['auth' => ['lockout' => ['max_failures' => 3]]], $this->dir->path . '/var');
        $page = $this->app($config)->handle(
            $this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())),
        );

        $failed = $this->submitLogin($page, 'wrong-password', $config);
        self::assertSame(400, $failed->status);
        self::assertStringContainsString('Email address or password is incorrect.', $failed->body);
        self::assertStringContainsString(
            'value="' . TestConfig::EMAIL . '"',
            $failed->body,
            'the address is kept',
        );
        $this->submitLogin($page, 'wrong-password', $config);
        $this->submitLogin($page, 'wrong-password', $config);

        $locked = $this->submitLogin($page, TestConfig::PASSWORD, $config);
        self::assertSame(429, $locked->status, 'even the right password waits');
        self::assertCount(3, $this->audit->events('oauth_login_failed'));
    }

    public function testOnlyAllowedMailDomainsMaySignIn(): void
    {
        $page = $this->app()->handle($this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())));
        $this->accounts = [];

        $response = $this->submitLogin($page, TestConfig::PASSWORD, null, 'someone@other.example');

        self::assertSame(400, $response->status);
        self::assertStringContainsString('This email address cannot sign in here.', $response->body);
        self::assertSame([], $this->accounts, 'the IMAP server is not even asked');
    }

    public function testLoginWithoutTheCookieOrFromAnotherOriginIsRefused(): void
    {
        $page = $this->app()->handle($this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())));

        self::assertSame(403, $this->submitLogin($page, cookie: false)->status);
        self::assertSame(403, $this->submitLogin($page, origin: 'https://evil.example')->status);
        // With Referrer-Policy: same-origin, browsers send the real origin on this form's POST. "null" (an
        // attacker's page with no-referrer, a sandboxed frame) and no Origin at all are refused (M7 review).
        self::assertSame(403, $this->submitLogin($page, origin: 'null')->status);
        self::assertSame(403, $this->submitLogin($page, origin: null)->status);
        self::assertSame(302, $this->submitLogin($page, origin: self::OWN_ORIGIN)->status);
    }

    public function testLoginPageIsEnglishByDefaultWithExplicitConsent(): void
    {
        $page = $this->app()->handle($this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())));
        self::assertSame(200, $page->status);
        self::assertStringContainsString('lang="en"', $page->body);
        self::assertStringContainsString('Sign in and allow', $page->body);
        self::assertStringContainsString('after you explicitly confirm a complete preview', $page->body);
    }

    public function testLoginPageFollowsTheBrowserLanguageInSwissGerman(): void
    {
        $page = $this->app()->handle($this->get(
            '/mcp/authorize',
            $this->authorizeQuery(TestConfig::pkce()),
            headers: ['Accept-Language' => 'de-CH,de;q=0.9,en;q=0.8'],
        ));
        self::assertSame(200, $page->status);
        self::assertStringContainsString('lang="de"', $page->body);
        self::assertStringNotContainsString('ß', $page->body, 'Swiss spelling');
        self::assertStringContainsString('E-Mail-Adresse', $page->body);
        self::assertStringContainsString('Anmelden und erlauben', $page->body);
        self::assertStringContainsString('nach deiner ausdrücklichen Bestätigung', $page->body);
    }

    public function testTheLoginFormSendsItsOriginButNoReferrerToOtherSites(): void
    {
        $page = $this->app()->handle($this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())));

        self::assertSame('same-origin', $page->headers['Referrer-Policy']);
    }

    public function testControlCharactersInThePasswordAreRefusedBeforeTheImapServerIsAsked(): void
    {
        $page = $this->app()->handle($this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())));
        $this->accounts = [];

        foreach (["secret\rA1 LOGOUT", "secret\x00", "secret\x7f"] as $password) {
            $response = $this->submitLogin($page, $password);
            self::assertSame(400, $response->status);
            self::assertStringContainsString('This email address cannot sign in here.', $response->body);
        }
        self::assertSame([], $this->accounts, 'the IMAP server is not even asked');
    }

    public function testTamperedLoginRequestIsRefused(): void
    {
        $response = $this->app()->handle($this->post('/mcp/authorize', [
            'request' => 'pim_rq_forged',
            'email' => TestConfig::EMAIL,
            'password' => TestConfig::PASSWORD,
        ], ['Cookie' => 'pim_login=x'], self::BROWSER_IP));

        self::assertSame(400, $response->status);
    }

    // ---- the resource server ----

    public function testMcpWithoutTokenPointsToTheMetadata(): void
    {
        $missing = $this->app()->handle($this->mcp(null));
        $garbage = $this->app()->handle($this->mcp('pim_at_garbage'));

        self::assertSame(401, $missing->status);
        self::assertSame(
            'Bearer resource_metadata="https://example.com/mcp/.well-known/oauth-protected-resource", scope="mail"',
            $missing->headers['WWW-Authenticate'],
        );
        self::assertStringEndsWith(', error="invalid_token"', $garbage->headers['WWW-Authenticate']);
    }

    public function testTokensForOtherResourcesOrOfOtherTypesAreRejected(): void
    {
        $sealer = new Sealer(str_repeat('k', 32));
        $claims = [
            'jti' => 'j', 'gid' => 'g', 'sub' => TestConfig::EMAIL, 'pwd' => 'p', 'cid' => TestConfig::CLIENT,
            'aud' => 'https://other.example/mcp/', 'scope' => 'mail', 'exp' => time() + 60,
        ];

        $otherAudience = $this->app()->handle($this->mcp($sealer->seal(Sealer::ACCESS_TOKEN, $claims)));
        $expired = $this->app()->handle($this->mcp($sealer->seal(
            Sealer::ACCESS_TOKEN,
            ['aud' => TestConfig::RESOURCE, 'exp' => time() - 1] + $claims,
        )));
        $refreshAsAccess = $this->app()->handle($this->mcp($this->tokens()['refresh_token']));

        self::assertSame(401, $otherAudience->status);
        self::assertSame(401, $expired->status);
        self::assertSame(401, $refreshAsAccess->status);
        self::assertSame(
            ['audience', 'expired', 'invalid'],
            array_column($this->audit->events('auth_failed'), 'reason'),
        );
    }

    public function testExpiredCodesRefreshTokensAndLoginFormsAreRefused(): void
    {
        $sealer = new Sealer(str_repeat('k', 32));
        $past = time() - 1;
        $pkce = TestConfig::pkce();
        $base = [
            'jti' => 'j', 'gid' => 'g', 'sub' => TestConfig::EMAIL, 'pwd' => TestConfig::PASSWORD,
            'cid' => TestConfig::CLIENT, 'aud' => TestConfig::RESOURCE, 'scope' => 'mail', 'exp' => $past,
        ];
        $code = $sealer->seal(Sealer::AUTHORIZATION_CODE, $base + [
            'ru' => TestConfig::REDIRECT,
            'cc' => $pkce['challenge'],
        ]);
        $refresh = $sealer->seal(Sealer::REFRESH_TOKEN, $base);
        $form = $sealer->seal(Sealer::LOGIN_REQUEST, [
            'cid' => TestConfig::CLIENT, 'ru' => TestConfig::REDIRECT, 'cc' => $pkce['challenge'],
            'csrf' => 'c', 'exp' => $past,
        ]);

        self::assertSame('invalid_grant', $this->exchange($code, $pkce['verifier'])['body']['error']);
        self::assertSame('invalid_grant', $this->refresh($refresh)['body']['error']);
        $login = $this->app()->handle($this->post('/mcp/authorize', [
            'request' => $form,
            'email' => TestConfig::EMAIL,
            'password' => TestConfig::PASSWORD,
        ], ['Cookie' => 'pim_login=c'], self::BROWSER_IP));
        self::assertSame(400, $login->status);
        self::assertStringContainsString('The sign-in has expired.', $login->body);
    }

    public function testRemovedClientLosesAccessAtOnce(): void
    {
        $tokens = $this->tokens();
        $config = TestConfig::config(['auth' => ['oauth' => ['clients' => [[
            'id' => 'someone-else',
            'secret_hash' => null,
            'redirect_uris' => ['https://client.example/cb'],
        ]]]]], $this->dir->path . '/var');

        self::assertSame(401, $this->app($config)->handle($this->mcp($tokens['access_token']))->status);
    }

    public function testExactOwnerCanLoginButAnotherMailboxCannot(): void
    {
        $config = TestConfig::config(['auth' => ['oauth' => [
            'allowed_emails' => [TestConfig::EMAIL],
        ]]], $this->dir->path . '/var');
        $page = $this->app($config)->handle($this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())));
        $this->accounts = [];
        $denied = $this->submitLogin($page, TestConfig::PASSWORD, $config, 'another@example.com');
        self::assertSame(400, $denied->status);
        self::assertSame([], $this->accounts);
        self::assertSame(302, $this->submitLogin($page, TestConfig::PASSWORD, $config)->status);
    }

    public function testRemovedMailboxLosesAccessAndCannotRefresh(): void
    {
        $tokens = $this->tokens();
        $config = TestConfig::config(['auth' => ['oauth' => [
            'allowed_emails' => ['another@example.com'],
        ]]], $this->dir->path . '/var');
        $this->accounts = [];
        self::assertSame(401, $this->app($config)->handle($this->mcp($tokens['access_token']))->status);
        $refresh = $this->app($config)->handle($this->post('/mcp/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
        ], ['Authorization' => self::basic()]));
        self::assertSame(400, $refresh->status);
        self::assertSame('invalid_grant', $this->json($refresh)['error']);
        self::assertSame([], $this->accounts);
    }

    public function testRemovedMailboxCannotExchangeAnOutstandingCode(): void
    {
        $pkce = TestConfig::pkce();
        $code = $this->loginForCode($pkce);
        $config = TestConfig::config(['auth' => ['oauth' => [
            'allowed_emails' => ['another@example.com'],
        ]]], $this->dir->path . '/var');
        $response = $this->app($config)->handle($this->post('/mcp/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => TestConfig::REDIRECT,
            'code_verifier' => $pkce['verifier'],
        ], ['Authorization' => self::basic()]));
        self::assertSame(400, $response->status);
        self::assertSame('invalid_grant', $this->json($response)['error']);
    }

    // ---- metadata and IP restriction ----

    public function testDiscoveryDocuments(): void
    {
        $resource = $this->json(
            $this->app()->handle($this->get('/mcp/.well-known/oauth-protected-resource', [], '', self::SERVER_IP)),
        );
        self::assertSame(TestConfig::RESOURCE, $resource['resource']);
        self::assertSame([TestConfig::ISSUER], $resource['authorization_servers']);
        self::assertSame(['mail'], $resource['scopes_supported']);

        foreach (['/mcp/.well-known/openid-configuration', '/.well-known/oauth-authorization-server/mcp'] as $path) {
            $server = $this->json($this->app()->handle($this->get($path, [], '', self::SERVER_IP)));
            self::assertSame(TestConfig::ISSUER, $server['issuer'], $path);
            self::assertSame('https://example.com/mcp/authorize', $server['authorization_endpoint']);
            self::assertSame('https://example.com/mcp/token', $server['token_endpoint']);
            self::assertSame(['S256'], $server['code_challenge_methods_supported']);
            self::assertTrue($server['authorization_response_iss_parameter_supported']);
            self::assertArrayNotHasKey('registration_endpoint', $server);
        }
    }

    public function testOnlyTheLoginPageIsOpenToEveryIp(): void
    {
        $app = $this->app();

        $login = $app->handle($this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())));
        self::assertSame(200, $login->status);
        self::assertSame(403, $app->handle($this->get('/mcp/.well-known/oauth-protected-resource', []))->status);
        $token = $app->handle($this->post('/mcp/token', ['grant_type' => 'refresh_token'], [], self::BROWSER_IP));
        self::assertSame(403, $token->status);
        self::assertSame(403, $app->handle($this->mcp('x', self::BROWSER_IP))->status);
    }

    public function testAnAnySourceIpClientWorksFromOutsideTheAllowedIps(): void
    {
        $cloud = '192.0.2.50';
        $this->config = TestConfig::config(['auth' => ['oauth' => ['clients' => [
            [
                'id' => TestConfig::CLIENT,
                'secret_hash' => ClientSecret::hash(TestConfig::CLIENT_SECRET),
                'redirect_uris' => [TestConfig::REDIRECT],
                'any_source_ip' => true,
            ],
            [
                'id' => TestConfig::PUBLIC_CLIENT,
                'secret_hash' => null,
                'redirect_uris' => [TestConfig::PUBLIC_REDIRECT],
            ],
        ]]]], $this->dir->path . '/var');
        $app = $this->app();

        $metadata = $app->handle($this->get('/mcp/.well-known/oauth-protected-resource', [], '', $cloud));
        self::assertSame(200, $metadata->status, 'discovery works from the cloud');
        self::assertSame(401, $app->handle($this->mcp(null, $cloud))->status, 'challenge, not 403');

        $pkce = TestConfig::pkce();
        $exchange = $app->handle($this->post('/mcp/token', [
            'grant_type' => 'authorization_code',
            'code' => $this->loginForCode($pkce),
            'redirect_uri' => TestConfig::REDIRECT,
            'code_verifier' => $pkce['verifier'],
            'resource' => TestConfig::RESOURCE,
        ], ['Authorization' => self::basic()], $cloud));
        self::assertSame(200, $exchange->status, $exchange->body);
        $tokens = $this->json($exchange);
        self::assertSame(200, $app->handle($this->mcp((string) $tokens['access_token'], $cloud))->status);

        $refresh = $app->handle($this->post('/mcp/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $tokens['refresh_token'],
        ], ['Authorization' => self::basic()], $cloud));
        self::assertSame(200, $refresh->status, $refresh->body);

        // The secret is what replaces the IP check: without it, nothing.
        $wrongSecret = $app->handle($this->post('/mcp/token', ['grant_type' => 'refresh_token'], [
            'Authorization' => 'Basic ' . base64_encode(TestConfig::CLIENT . ':wrong'),
        ], $cloud));
        self::assertSame(401, $wrongSecret->status);

        // Other clients stay restricted to the allowed IPs, at the token endpoint and at /mcp.
        $public = $app->handle($this->post('/mcp/token', [
            'grant_type' => 'refresh_token',
            'client_id' => TestConfig::PUBLIC_CLIENT,
        ], [], $cloud));
        self::assertSame(403, $public->status, $public->body);
        $publicToken = TestConfig::accessToken(['cid' => TestConfig::PUBLIC_CLIENT]);
        self::assertSame(403, $app->handle($this->mcp($publicToken, $cloud))->status);
        self::assertSame(200, $app->handle($this->mcp($publicToken))->status, 'still fine from an allowed IP');
        self::assertCount(2, $this->audit->events('ip_refused'));
    }

    public function testPlainHttpIsRefusedOnEveryRoute(): void
    {
        $app = $this->app();
        $requests = [
            'mcp' => $this->mcp(null),
            'token' => $this->post('/mcp/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x']),
            'metadata' => $this->get('/mcp/.well-known/oauth-protected-resource', [], '', self::SERVER_IP),
            'login page' => $this->get('/mcp/authorize', $this->authorizeQuery(TestConfig::pkce())),
        ];

        foreach ($requests as $name => $request) {
            $response = $app->handle(self::overPlainHttp($request));
            self::assertSame(403, $response->status, $name);
            self::assertStringContainsString('HTTPS', $response->body, $name);
            self::assertArrayNotHasKey('Set-Cookie', $response->headers, $name);
            self::assertArrayNotHasKey('WWW-Authenticate', $response->headers, $name);
        }
        self::assertSame([], $this->audit->events('auth_failed'), 'refused before authentication: no lockout count');
    }

    public function testPlainHttpWorksWhenTheResourceItselfIsHttpForLocalTesting(): void
    {
        $config = TestConfig::config(
            ['auth' => ['oauth' => ['resource' => 'http://127.0.0.1:18080/']]],
            $this->dir->path . '/var',
        );

        $metadata = $this->app($config)->handle(
            self::overPlainHttp($this->get('/.well-known/oauth-protected-resource', [], '', self::SERVER_IP)),
        );

        self::assertSame(200, $metadata->status);
    }

    public function testRouting(): void
    {
        self::assertSame(Application::ROUTE_AUTHORIZE, Application::route('/mcp/authorize'));
        self::assertSame(Application::ROUTE_TOKEN, Application::route('/token'));
        self::assertSame(
            Application::ROUTE_RESOURCE_METADATA,
            Application::route('/.well-known/oauth-protected-resource/mcp'),
        );
        self::assertSame(
            Application::ROUTE_SERVER_METADATA,
            Application::route('/mcp/.well-known/openid-configuration'),
        );
        // Forwarded from the site root (docs/deploy-xserver.md 5).
        self::assertSame(
            Application::ROUTE_SERVER_METADATA,
            Application::route('/.well-known/oauth-authorization-server/mcp'),
        );
        self::assertSame(Application::ROUTE_MCP, Application::route('/mcp/'));
        self::assertSame(Application::ROUTE_MCP, Application::route('/mcp/index.php'));
    }

    // ---- helpers ----

    /**
     * @return array{access_token: string, refresh_token: string}
     */
    private function tokens(): array
    {
        $pkce = TestConfig::pkce();
        $tokens = $this->exchange($this->loginForCode($pkce), $pkce['verifier']);
        self::assertSame(200, $tokens['status']);

        return [
            'access_token' => (string) $tokens['body']['access_token'],
            'refresh_token' => (string) $tokens['body']['refresh_token'],
        ];
    }

    /**
     * @param array{verifier: string, challenge: string} $pkce
     * @param array<string, string> $query
     */
    private function loginForCode(array $pkce, array $query = []): string
    {
        $page = $this->app()->handle($this->get('/mcp/authorize', $query + $this->authorizeQuery($pkce)));
        self::assertSame(200, $page->status, $page->body);
        $redirect = $this->submitLogin($page);
        self::assertSame(302, $redirect->status, $redirect->body);
        parse_str((string) parse_url($redirect->headers['Location'], PHP_URL_QUERY), $params);
        self::assertIsString($params['code']);

        return $params['code'];
    }

    private function submitLogin(
        Response $page,
        string $password = TestConfig::PASSWORD,
        ?Config $config = null,
        string $email = TestConfig::EMAIL,
        bool $cookie = true,
        ?string $origin = self::OWN_ORIGIN,
    ): Response {
        preg_match('/name="request" value="([^"]+)"/', $page->body, $m);
        preg_match('/pim_login=([^;]*)/', $page->headers['Set-Cookie'] ?? '', $c);
        $headers = $cookie ? ['Cookie' => 'other=1; pim_login=' . ($c[1] ?? '')] : [];
        if ($origin !== null) {
            $headers['Origin'] = $origin;
        }

        return $this->app($config)->handle($this->post('/mcp/authorize', [
            'request' => html_entity_decode($m[1] ?? ''),
            'email' => $email,
            'password' => $password,
        ], $headers, self::BROWSER_IP));
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
     */
    private function exchange(
        string $code,
        string $verifier,
        array $extra = [],
        ?string $secret = TestConfig::CLIENT_SECRET,
    ): array {
        $headers = $secret === null
            ? []
            : ['Authorization' => 'Basic ' . base64_encode(TestConfig::CLIENT . ':' . $secret)];
        $response = $this->app()->handle($this->post('/mcp/token', $extra + [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => TestConfig::REDIRECT,
            'code_verifier' => $verifier,
            'resource' => TestConfig::RESOURCE,
        ], $headers));

        return ['status' => $response->status, 'body' => $this->json($response), 'headers' => $response->headers];
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function refresh(string $refreshToken, array $extra = []): array
    {
        $response = $this->app()->handle($this->post('/mcp/token', $extra + [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ], ['Authorization' => self::basic()]));

        return ['status' => $response->status, 'body' => $this->json($response)];
    }

    /**
     * @param array{verifier: string, challenge: string} $pkce
     *
     * @return array<string, string>
     */
    private function authorizeQuery(array $pkce): array
    {
        return [
            'response_type' => 'code',
            'client_id' => TestConfig::CLIENT,
            'redirect_uri' => TestConfig::REDIRECT,
            'state' => 'xyz',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'resource' => TestConfig::RESOURCE,
            'scope' => 'mail',
        ];
    }

    private static function overPlainHttp(Request $request): Request
    {
        $headers = [];
        foreach (['Authorization', 'Content-Type', 'Cookie', 'MCP-Protocol-Version', 'Mcp-Method'] as $name) {
            $value = $request->header($name);
            if ($value !== null) {
                $headers[$name] = $value;
            }
        }

        return new Request(
            $request->method,
            $headers,
            $request->body,
            $request->bodyTooLarge,
            $request->remoteAddr,
            $request->path,
            $request->queryString,
            false,
        );
    }

    private function firstAccount(): Account
    {
        self::assertArrayHasKey(0, $this->accounts, 'the mailbox factory was called');

        return $this->accounts[0];
    }

    private static function basic(): string
    {
        return 'Basic ' . base64_encode(TestConfig::CLIENT . ':' . TestConfig::CLIENT_SECRET);
    }

    private function app(?Config $config = null): Application
    {
        $config ??= $this->config ?? TestConfig::config([], $this->dir->path . '/var');

        return new Application(
            $config,
            $this->audit,
            new Lockout($this->dir->path . '/lockout', $config->lockout),
            function (Account $account): FakeMailbox {
                $this->accounts[] = $account;
                $mailbox = new FakeMailbox();
                if ($this->imapDown) {
                    $mailbox->failWith = MailException::unavailable();
                } elseif ($account->password() !== $this->password) {
                    $mailbox->failWith = MailException::loginFailed();
                }

                return $mailbox;
            },
            new IdStore($this->dir->path . '/oauth'),
        );
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function get(
        string $path,
        array $query,
        string $rawQuery = '',
        string $ip = self::BROWSER_IP,
        array $headers = [],
    ): Request {
        $queryString = $rawQuery !== '' ? $rawQuery : http_build_query($query);

        return new Request('GET', $headers, '', false, $ip, $path, $queryString);
    }

    /**
     * @param array<string, string> $form
     * @param array<string, string> $headers
     */
    private function post(string $path, array $form, array $headers = [], string $ip = self::SERVER_IP): Request
    {
        return new Request(
            'POST',
            $headers + ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query($form),
            false,
            $ip,
            $path,
        );
    }

    private function mcp(?string $token, string $ip = self::SERVER_IP): Request
    {
        $headers = [
            'Content-Type' => 'application/json',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ]],
        ], JSON_THROW_ON_ERROR);

        return new Request('POST', $headers, $body, false, $ip, '/mcp/');
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded, $response->body);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}

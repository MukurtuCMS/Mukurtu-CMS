<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\jsonapi\Routing\Routes;
use Drupal\mukurtu_api\Device\Devices;
use Drupal\mukurtu_api\Device\SignInSetup;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests app sign-in and signed-in devices (#2900).
 *
 * Runs the real OAuth 2 flow: the authorize page as a signed-in person, then
 * the token endpoint with PKCE, then API requests with the bearer token.
 */
#[Group('mukurtu_api')]
final class SignInDevicesTest extends ProtocolFixturesKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * KernelTestBase merges these with the parent class's modules.
   */
  protected static $modules = ['consumers', 'simple_oauth'];

  /**
   * The shared app's redirect URI.
   */
  private const REDIRECT = 'org.mukurtucms.mobile://oauth/callback';

  /**
   * Someone who may manage everyone's devices.
   */
  private UserInterface $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    // Keys are generated in private files.
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installSchema('mukurtu_api', [Devices::TABLE]);
    $this->installConfig(['simple_oauth', 'mukurtu_api']);
    Role::create(['id' => 'mukurtu_manager', 'label' => 'Mukurtu Manager'])->save();
    $this->container->get(SignInSetup::class)->setUp();
    $this->manager = User::create(['name' => 'manager', 'status' => 1, 'roles' => ['mukurtu_manager']]);
    $this->manager->save();
  }

  /**
   * Setting up creates keys, the app's consumer and the manager permission.
   */
  public function testSetUp(): void {
    $settings = $this->config('simple_oauth.settings');
    $this->assertSame('private://simple_oauth/private.key', $settings->get('private_key'));
    $file_system = $this->container->get('file_system');
    $private = $file_system->realpath('private://simple_oauth/private.key');
    $this->assertFileExists($private);
    $this->assertSame('0600', substr(sprintf('%o', fileperms($private)), -4));

    $consumers = $this->container->get('entity_type.manager')->getStorage('consumer')
      ->loadByProperties(['client_id' => SignInSetup::CLIENT_ID]);
    $this->assertCount(1, $consumers);
    $consumer = reset($consumers);
    $this->assertSame('Mukurtu Mobile', $consumer->label());
    $this->assertFalse((bool) $consumer->get('confidential')->value);
    $this->assertTrue((bool) $consumer->get('pkce')->value);
    $this->assertSame(300, (int) $consumer->get('access_token_expiration')->value);
    $this->assertSame(2592000, (int) $consumer->get('refresh_token_expiration')->value);
    $this->assertTrue(Role::load('mukurtu_manager')->hasPermission(SignInSetup::MANAGE_ALL));
    $this->assertTrue(Role::load('authenticated')->hasPermission(SignInSetup::SIGN_IN));

    // Running again keeps the keys and doesn't add a second consumer.
    $key = file_get_contents($private);
    $this->container->get(SignInSetup::class)->setUp();
    $this->assertSame($key, file_get_contents($private));
    $this->assertCount(1, $this->container->get('entity_type.manager')->getStorage('consumer')
      ->loadByProperties(['client_id' => SignInSetup::CLIENT_ID]));
  }

  /**
   * A token acts as the person it was issued to, and no one else.
   */
  public function testTokenActsAsItsPerson(): void {
    $member = $this->signIn($this->member, 'Member phone');
    $outsider = $this->signIn($this->outsider, 'Outsider phone');
    $secret = '/jsonapi/mukurtu/v1/items/' . $this->fixtures['secret_node']->uuid();

    [$status, $body] = $this->send('GET', $secret, ['token' => $member['access_token']]);
    $this->assertSame(200, $status, json_encode($body));
    $this->assertStringContainsString('SECRET', json_encode($body));
    [$status] = $this->send('GET', $secret, ['token' => $outsider['access_token']]);
    $this->assertSame(404, $status);

    [$status, $body] = $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $member['access_token']]);
    $this->assertSame(200, $status, json_encode($body));
    $this->assertCount(1, $body['data']);
    $device = $body['data'][0];
    $this->assertSame('mukurtu--device', $device['type']);
    $this->assertSame('Member phone', $device['attributes']['name']);
    $this->assertSame('Mukurtu Mobile', $device['attributes']['app']);
    $this->assertTrue($device['attributes']['current']);

    [, $body] = $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $outsider['access_token']]);
    $this->assertSame(['Outsider phone'], array_column(array_column($body['data'], 'attributes'), 'name'));

    // Anyone not signed in gets nothing.
    [$status] = $this->send('GET', '/jsonapi/mukurtu/v1/devices');
    $this->assertSame(403, $status);
    [$status] = $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => 'not-a-token']);
    $this->assertSame(401, $status);
  }

  /**
   * Refresh tokens rotate, and a reused one signs its device out.
   */
  public function testRefreshTokensRotate(): void {
    $first = $this->signIn($this->member, 'Member phone');
    $second = $this->refresh($first['refresh_token']);
    $this->assertArrayHasKey('access_token', $second, json_encode($second));

    $this->assertSame(200, $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $second['access_token']])[0]);
    $this->assertSame(401, $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $first['access_token']])[0]);

    // Still one device, kept across the refresh.
    [, $body] = $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $second['access_token']]);
    $this->assertSame(['Member phone'], array_column(array_column($body['data'], 'attributes'), 'name'));

    // The old refresh token no longer works, and using it signs the device
    // out: whoever holds the newer tokens loses them too.
    $reused = $this->refresh($first['refresh_token']);
    $this->assertSame('invalid_grant', $reused['error'] ?? NULL, json_encode($reused));
    $this->assertSame(401, $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $second['access_token']])[0]);
    $this->assertSame('invalid_grant', $this->refresh($second['refresh_token'])['error'] ?? NULL);
    $this->assertSame([], $this->devicesOf($this->member));
  }

  /**
   * Signing a device out stops its next request, and only that device's.
   */
  public function testSignOutDevice(): void {
    // JSON:API's read-only mode, on by default, refuses every write to a
    // JSON:API route, so signing out must not be one.
    $route = $this->container->get('router.route_provider')->getRouteByName('mukurtu_api.device');
    $this->assertFalse($route->hasDefault(Routes::JSON_API_ROUTE_FLAG_KEY));
    $this->assertSame(['DELETE'], $route->getMethods());

    $phone = $this->signIn($this->member, 'Phone');
    $tablet = $this->signIn($this->member, 'Tablet');
    $id = $this->deviceId($phone['access_token']);

    [$status] = $this->send('DELETE', "/jsonapi/mukurtu/v1/devices/$id", ['token' => $tablet['access_token']]);
    $this->assertSame(204, $status);
    $this->assertSame(401, $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $phone['access_token']])[0]);
    $this->assertSame('invalid_grant', $this->refresh($phone['refresh_token'])['error'] ?? NULL);

    [$status, $body] = $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $tablet['access_token']]);
    $this->assertSame(200, $status);
    $this->assertSame(['Tablet'], array_column(array_column($body['data'], 'attributes'), 'name'));
  }

  /**
   * Only managers, from the website, can see or sign out others' devices.
   */
  public function testOtherPeoplesDevices(): void {
    $member = $this->signIn($this->member, 'Member phone');
    $outsider = $this->signIn($this->outsider, 'Outsider phone');
    $id = $this->deviceId($member['access_token']);
    $others = '/jsonapi/mukurtu/v1/devices?filter[user]=' . $this->member->uuid();

    // Someone else gets the same answer as for a device that doesn't exist.
    [$status] = $this->send('DELETE', "/jsonapi/mukurtu/v1/devices/$id", ['token' => $outsider['access_token']]);
    $this->assertSame(404, $status);
    [$status] = $this->send('GET', $others, ['token' => $outsider['access_token']]);
    $this->assertSame(403, $status);
    [$status] = $this->send('GET', $others, ['account' => $this->outsider]);
    $this->assertSame(403, $status);

    // A manager's app token carries only the Authenticated role.
    $manager = $this->signIn($this->manager, 'Manager phone');
    [$status] = $this->send('GET', $others, ['token' => $manager['access_token']]);
    $this->assertSame(403, $status);
    [$status] = $this->send('DELETE', "/jsonapi/mukurtu/v1/devices/$id", ['token' => $manager['access_token']]);
    $this->assertSame(404, $status);

    // Signed in to the website, the manager can do both.
    [$status, $body] = $this->send('GET', $others, ['account' => $this->manager]);
    $this->assertSame(200, $status, json_encode($body));
    $this->assertSame(['Member phone'], array_column(array_column($body['data'], 'attributes'), 'name'));
    $this->assertFalse($body['data'][0]['attributes']['current']);
    [$status] = $this->send('DELETE', "/jsonapi/mukurtu/v1/devices/$id", ['account' => $this->manager]);
    $this->assertSame(204, $status);
    $this->assertSame(401, $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $member['access_token']])[0]);

    // Asking for oneself by UUID needs no permission.
    [$status] = $this->send('GET', '/jsonapi/mukurtu/v1/devices?filter[user]=' . $this->outsider->uuid(), ['token' => $outsider['access_token']]);
    $this->assertSame(200, $status);
  }

  /**
   * Device names come from the app, or a guess from the User-Agent.
   */
  public function testDeviceNames(): void {
    $long = str_repeat('x', 150);
    $this->signIn($this->member, "  Maria's\tphone  ");
    $this->signIn($this->outsider, $long);
    $this->signIn($this->manager, NULL, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15');
    $this->assertSame(["Maria's phone"], array_column($this->devicesOf($this->member), 'name'));
    $this->assertSame([str_repeat('x', Devices::NAME_LENGTH)], array_column($this->devicesOf($this->outsider), 'name'));
    $this->assertSame(['iPhone, iOS 18.1'], array_column($this->devicesOf($this->manager), 'name'));

    $this->assertSame('Android 15', Devices::nameFromUserAgent('Mozilla/5.0 (Linux; Android 15; Pixel 8) AppleWebKit/537.36'));
    $this->assertNull(Devices::nameFromUserAgent('okhttp/4.12.0'));
  }

  /**
   * Cron deletes devices whose tokens have all expired.
   */
  public function testCronForgetsExpiredDevices(): void {
    $this->signIn($this->member, 'Old phone');
    $this->signIn($this->outsider, 'Current phone');
    $storage = $this->container->get('entity_type.manager')->getStorage('oauth2_token');
    foreach ($storage->loadByProperties(['auth_user_id' => $this->member->id()]) as $token) {
      $token->set('expire', 1)->save();
    }
    $this->assertSame([], $this->devicesOf($this->member));

    $this->container->get('cron')->run();
    $rows = $this->container->get('database')->select(Devices::TABLE, 'd')->fields('d', ['name'])->execute()->fetchCol();
    $this->assertSame(['Current phone'], $rows);
  }

  /**
   * Signs someone in to the app, as the app would.
   *
   * @return array
   *   The token response.
   */
  private function signIn(AccountInterface $account, ?string $device_name, ?string $user_agent = NULL): array {
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, TRUE)), '+/', '-_'), '=');
    $query = http_build_query([
      'response_type' => 'code',
      'client_id' => SignInSetup::CLIENT_ID,
      'redirect_uri' => self::REDIRECT,
      'scope' => SignInSetup::SCOPE,
      'code_challenge' => $challenge,
      'code_challenge_method' => 'S256',
      'state' => 'test',
    ]);
    [$status, , $response] = $this->send('GET', "/oauth/authorize?$query", ['account' => $account]);
    $this->assertSame(302, $status, (string) $response->getContent());
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $redirect);
    $this->assertArrayHasKey('code', $redirect, (string) $response->headers->get('Location'));

    $form = [
      'grant_type' => 'authorization_code',
      'client_id' => SignInSetup::CLIENT_ID,
      'code' => $redirect['code'],
      'redirect_uri' => self::REDIRECT,
      'code_verifier' => $verifier,
    ];
    if ($device_name !== NULL) {
      $form['device_name'] = $device_name;
    }
    $headers = $user_agent === NULL ? [] : ['User-Agent' => $user_agent];
    [$status, $body] = $this->send('POST', '/oauth/token', ['form' => $form, 'headers' => $headers]);
    $this->assertSame(200, $status, json_encode($body));
    return $body;
  }

  /**
   * Swaps a refresh token for new tokens.
   *
   * @return array
   *   The token response, or the error.
   */
  private function refresh(string $refresh_token): array {
    return $this->send('POST', '/oauth/token', [
      'form' => [
        'grant_type' => 'refresh_token',
        'client_id' => SignInSetup::CLIENT_ID,
        'refresh_token' => $refresh_token,
      ],
    ])[1];
  }

  /**
   * Gets the ID of the device an access token belongs to.
   */
  private function deviceId(string $access_token): string {
    [, $body] = $this->send('GET', '/jsonapi/mukurtu/v1/devices', ['token' => $access_token]);
    foreach ($body['data'] as $device) {
      if ($device['attributes']['current']) {
        return $device['id'];
      }
    }
    $this->fail('No current device.');
  }

  /**
   * Gets someone's signed-in devices from the store.
   */
  private function devicesOf(AccountInterface $account): array {
    return $this->container->get(Devices::class)->forUser((int) $account->id());
  }

  /**
   * Sends a request.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path, with any query string.
   * @param array $options
   *   Any of: account (signed in to the website), token (an app access
   *   token), form (form fields to post) and headers.
   *
   * @return array{0: int, 1: array, 2: \Symfony\Component\HttpFoundation\Response}
   *   The status, the decoded body and the response.
   */
  private function send(string $method, string $path, array $options = []): array {
    $this->resetRequestState();
    // An HTML error page leaves the router with its own GET-only context.
    // Each real request is a new process, so give it the shared one back.
    // @see \Drupal\Core\EventSubscriber\DefaultExceptionHtmlSubscriber::makeSubrequest()
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    $this->container->get('current_user')->setAccount($options['account'] ?? new AnonymousUserSession());
    $request = Request::create($path, $method, $options['form'] ?? []);
    $request->headers->set('Accept', 'application/vnd.api+json');
    if (isset($options['form'])) {
      $request->headers->set('Content-Type', 'application/x-www-form-urlencoded');
    }
    if (isset($options['token'])) {
      $request->headers->set('Authorization', 'Bearer ' . $options['token']);
    }
    foreach ($options['headers'] ?? [] as $name => $value) {
      $request->headers->set($name, $value);
    }
    $response = $this->container->get('http_kernel')->handle($request);
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE) ?? [], $response];
  }

}

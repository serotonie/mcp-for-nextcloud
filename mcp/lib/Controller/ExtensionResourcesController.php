<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Extension\Extension;
use OCA\Mcp\Extension\DelegatingResourceProvider;
use OCA\Mcp\Extension\ExtensionRegistry;
use OCA\Mcp\Extension\ResourcePermissions;
use OCA\Mcp\Modules\Mail\Integration\DelegatedMailFolders;
use OCA\Mcp\Modules\Mail\MailModule;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Psr\Container\ContainerInterface;

/** Admin-only and CSRF-protected by the framework defaults. */
class ExtensionResourcesController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private ResourcePermissions $permissions,
		private IUserManager $users,
		private IUserSession $session,
		private IAppManager $apps,
		private LoggerInterface $logger,
		private ContainerInterface $container,
	) {
		parent::__construct($appName, $request);
	}

	public function index(): JSONResponse {
		return $this->guard(function (): array {
			$modules = [];
			foreach ($this->extensions() as $id => $extension) {
				$modules[] = ['id' => $id, 'label' => $extension->label, 'operations' => $extension->operations,
					'delegation' => $extension->resources instanceof DelegatingResourceProvider];
			}
			return ['modules' => $modules];
		});
	}

	public function show(string $uid, string $module, bool $enumerate = true): JSONResponse {
		return $this->guard(function () use ($uid, $module, $enumerate): array {
			$extension = $this->extension($uid, $module);
			$state = $this->permissions->read($uid, $module, array_keys($extension->operations));
			if (!$enumerate) {
				return ['uid' => $uid, 'module' => $module, 'revision' => $state['revision'],
					'sourceUid' => $state['sourceUid'], 'rules' => (object)$state['rules']];
			}
			$source = $this->source($extension, $this->request->getParam('sourceUid', $state['sourceUid']), $uid);
			return ['uid' => $uid, 'module' => $module, 'revision' => $state['revision'],
				'sourceUid' => $source, 'rules' => (object)($source === $state['sourceUid'] ? $state['rules'] : []),
				'resources' => $this->resources($extension, $uid, $source)];
		});
	}

	public function update(string $uid, string $module): JSONResponse {
		return $this->guard(function () use ($uid, $module): array|JSONResponse {
			$extension = $this->extension($uid, $module);
			$expected = $this->request->getParam('revision');
			$rules = $this->request->getParam('rules');
			$source = $this->source($extension, $this->request->getParam('sourceUid'), $uid);
			if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected) || !is_array($rules)) {
				throw new \InvalidArgumentException('Invalid request');
			}
			$operations = array_keys($extension->operations);
			$rules = $this->permissions->validate($rules, $operations);
			$hasGrants = array_filter($rules, static fn (array $grants): bool => $grants !== []) !== [];
			$ids = $hasGrants ? array_column($this->resources($extension, $uid, $source), 'id') : [];
			foreach ($rules as $id => $grants) {
				if ($grants !== [] && !in_array((string)$id, $ids, true)) {
					throw new \InvalidArgumentException('Resource is no longer accessible');
				}
			}
			$actor = $this->session->getUser()?->getUID() ?? throw new \LogicException('Administrator session required');
			if (!$this->permissions->save($actor, $uid, $module, $operations, $expected, $rules, $source)) {
				return new JSONResponse(['error' => 'Permissions changed. Reload before saving.'], 409);
			}
			return ['saved' => true];
		});
	}

	private function extension(string $uid, string $module): Extension {
		$user = $this->users->get($uid);
		$extension = $this->extensions()[$module] ?? null;
		if ($user === null || $extension === null || !$this->apps->isEnabledForUser($extension->app, $user)) {
			throw new \InvalidArgumentException('Unknown user or extension');
		}
		return $extension;
	}

	/** @return array<string,Extension> */
	private function extensions(): array {
		$extensions = ExtensionRegistry::current()->resourceExtensions();
		$extensions[DelegatedMailFolders::MODULE] = new Extension(
			ExtensionRegistry::API_VERSION, 'mail', DelegatedMailFolders::MODULE, 'Delegated Mail folders',
			['access' => 'Allow access to this delegated folder, subject to Mail and MCP permissions'],
			new MailModule($this->container), $this->container->get(DelegatedMailFolders::class),
		);
		return $extensions;
	}

	private function source(Extension $extension, mixed $source, string $uid): ?string {
		if ($source === '' || $source === $uid) {
			$source = null;
		}
		if ($source !== null && (!is_string($source) || !$extension->resources instanceof DelegatingResourceProvider)) {
			throw new \InvalidArgumentException('This extension does not support the requested delegation.');
		}
		if ($source !== null) {
			$this->permissions->sourceUser($uid, $source, $extension->app);
		}
		return $source;
	}

	private function resources(Extension $extension, string $uid, ?string $source): array {
		$resources = $extension->resources instanceof DelegatingResourceProvider
			? $extension->resources->resourcesFor($uid, $source)
			: $extension->resources->resources($uid);
		$seen = [];
		foreach ($resources as $resource) {
			$id = $resource['id'] ?? null;
			if (!is_string($id) || $id === '' || strlen($id) > 200 || isset($seen[$id])
				|| !is_string($resource['name'] ?? null)) {
				throw new \UnexpectedValueException('Invalid extension resources');
			}
			$seen[$id] = true;
		}
		return $resources;
	}

	private function guard(callable $work): JSONResponse {
		try {
			$result = $work();
			return $result instanceof JSONResponse ? $result : new JSONResponse($result);
		} catch (\InvalidArgumentException $error) {
			return new JSONResponse(['error' => $error->getMessage()], 400);
		} catch (\Throwable $error) {
			$this->logger->error('MCP extension resources unavailable', ['app' => 'mcp', 'errorType' => get_class($error)]);
			return new JSONResponse(['error' => 'Resource permissions unavailable. Reload to verify whether a save completed.'], 503);
		}
	}
}

<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use InvalidArgumentException;
use OCA\Mcp\Mcp\Tools\ToolAutomaticPolicy;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

final class MyToolAutomaticController extends Controller {
	public function __construct(string $appName, IRequest $request, private IUserSession $session,
		private ToolAutomaticPolicy $policy, private ToolRegistry $registry, private LoggerInterface $logger) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null || !$user->isEnabled()) {
			return new JSONResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$options = $this->registry->automaticWriteOptions($user->getUID());
			return new JSONResponse(['options' => $options, 'rules' => $this->policy->settings($user->getUID(), $options)]);
		} catch (\Throwable $e) {
			$this->logger->error('Could not read unattended-action settings: {exception_class}', ['app' => 'mcp', 'exception_class' => $e::class]);
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	#[NoAdminRequired]
	public function update(array $rules): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null || !$user->isEnabled()) {
			return new JSONResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$options = $this->registry->automaticWriteOptions($user->getUID());
			$this->policy->save($user->getUID(), $rules, $options);
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'Invalid request'], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Could not save unattended-action settings: {exception_class}', ['app' => 'mcp', 'exception_class' => $e::class]);
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		return new JSONResponse(['saved' => true]);
	}
}

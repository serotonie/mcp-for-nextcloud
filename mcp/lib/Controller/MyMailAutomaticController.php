<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use InvalidArgumentException;
use OCA\Mcp\Modules\Mail\MailAutomaticPolicy;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

final class MyMailAutomaticController extends Controller {
	public function __construct(string $appName, IRequest $request, private IUserSession $session,
		private MailAutomaticPolicy $policy, private LoggerInterface $logger) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null || !$user->isEnabled()) {
			return new JSONResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new JSONResponse(['accounts' => $this->policy->accounts($user->getUID()), 'rules' => $this->policy->rules($user->getUID())]);
		} catch (\Throwable $e) {
			$this->logger->error('Could not read Mail automatic-write settings: {exception_class}', ['app' => 'mcp', 'exception_class' => $e::class]);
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
			$this->policy->save($user->getUID(), $rules);
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'Invalid request'], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Could not save Mail automatic-write settings: {exception_class}', ['app' => 'mcp', 'exception_class' => $e::class]);
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		return new JSONResponse(['saved' => true]);
	}
}

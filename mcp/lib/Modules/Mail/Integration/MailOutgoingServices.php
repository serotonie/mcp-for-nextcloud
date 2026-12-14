<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\MailUnavailableException;

trait MailOutgoingServices {
	private const TRANSMISSION_CLASS = 'OCA\\Mail\\Service\\MailTransmission';
	private const OUTBOX_SERVICE_CLASS = 'OCA\\Mail\\Service\\OutboxService';

	/**
	 * OCA\Mail\Service\MailTransmission, used through its native draft saves.
	 *
	 * @param string $userId authenticated user UID
	 * @return object OCA\Mail\Service\MailTransmission
	 * @throws MailUnavailableException when Mail is disabled or the class is not loaded
	 */
	public function transmission(string $userId): object {
		return $this->resolve(self::TRANSMISSION_CLASS, $userId);
	}

	/**
	 * Creates native draft data with Mail's own address parsing.
	 *
	 * @param string $userId authenticated user UID
	 * @param object $account OCA\Mail\Account the user owns
	 * @param string $to recipients, comma separated
	 * @param string $cc copy recipients, comma separated
	 * @param string $bcc blind copy recipients, comma separated
	 * @param string $subject subject
	 * @param string $body plain text or sanitized HTML
	 * @param bool $html native isHtml value
	 * @return object OCA\Mail\Model\NewMessageData
	 * @throws MailUnavailableException when Mail is disabled or a class is not loaded
	 */
	public function newMessageData(string $userId, object $account, string $to, string $cc, string $bcc, string $subject, string $body, bool $html = false): object {
		return MailNativeMessages::newMessageData($this->isEnabledFor($userId), $account, $to, $cc, $bcc, $subject, $body, $html);
	}

	/** Append a reply draft with the same MIME construction and events as Mail's draft save. */
	public function saveReplyDraft(string $userId, object $data, object $drafts, string $inReplyTo): array {
		return MailReplyDraft::save($this, $userId, $data, $drafts, $inReplyTo);
	}

	/**
	 * OCA\Mail\Service\OutboxService, used through saveMessage() and sendMessage().
	 *
	 * @param string $userId authenticated user UID
	 * @return object OCA\Mail\Service\OutboxService
	 * @throws MailUnavailableException when Mail is disabled or the class is not loaded
	 */
	public function outboxService(string $userId): object {
		return $this->resolve(self::OUTBOX_SERVICE_CLASS, $userId);
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param int $accountId the account it is sent from
	 * @param string $subject subject
	 * @param string $body plain text
	 * @param string|null $inReplyToMessageId the Message-ID of the message answered
	 * @return object OCA\Mail\Db\LocalMessage
	 * @throws MailUnavailableException when Mail is disabled or the class is not loaded
	 */
	public function newOutgoingMessage(string $userId, int $accountId, string $subject, string $body, ?string $inReplyToMessageId = null): object {
		return MailNativeMessages::newOutgoingMessage($this->isEnabledFor($userId), $accountId, $subject, $body, $inReplyToMessageId);
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param list<string> $names native status constant names
	 * @return array<string, int> constants available in the installed Mail
	 * @throws MailUnavailableException when Mail is disabled or the class is not loaded
	 */
	public function localMessageStatuses(string $userId, array $names): array {
		return MailNativeMessages::localMessageStatuses($this->isEnabledFor($userId), $names);
	}
}

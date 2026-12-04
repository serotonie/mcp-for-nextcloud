<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

/** Builds and appends a reply draft with the threading headers absent from Mail's native draft save. */
final class MailReplyDraft {
	public static function save(MailServices $services, string $userId, object $data, object $drafts, string $inReplyTo): array {
		$account = $data->getAccount();
		$events = \OCP\Server::get(\OCP\EventDispatcher\IEventDispatcher::class);
		$events->dispatch(\OCA\Mail\Events\SaveDraftEvent::class, new \OCA\Mail\Events\SaveDraftEvent($account, $data, null));
		$from = \OCA\Mail\Address::fromRaw($account->getName(), $account->getEMailAddress());
		$headers = new \Horde_Mime_Headers();
		$headers->addHeaderOb(\Horde_Mime_Headers_Date::create());
		$headers->addHeaderOb(\Horde_Mime_Headers_MessageId::create());
		$headers->addHeaderOb(new \Horde_Mime_Headers_Addresses('From', $from->toHorde()));
		$headers->addHeaderOb(new \Horde_Mime_Headers_Addresses('To', $data->getTo()->toHorde()));
		foreach (['Cc' => $data->getCc(), 'Bcc' => $data->getBcc()] as $name => $addresses) {
			if (count($addresses) > 0) {
				$headers->addHeaderOb(new \Horde_Mime_Headers_Addresses($name, $addresses->toHorde()));
			}
		}
		$headers->addHeader('Subject', $data->getSubject());
		$headers->addHeader('In-Reply-To', $inReplyTo);
		$headers->addHeader('References', $inReplyTo);
		$mail = new \Horde_Mime_Mail();
		if ($data->isHtml()) {
			$mail->setHtmlBody($data->getBody());
		} else {
			$mail->setBody($data->getBody());
		}
		$mail->send(new \Horde_Mail_Transport_Null(), false, false);
		$client = $services->clientFactory($userId)->getClient($account);
		try {
			$uid = $services->imapMessageMapper($userId)->save($client, $drafts, $mail->getBasePart()->toString([
				'encode' => \Horde_Mime_Part::ENCODE_7BIT | \Horde_Mime_Part::ENCODE_8BIT | \Horde_Mime_Part::ENCODE_BINARY,
				'headers' => $headers,
				'stream' => false,
			]), [\Horde_Imap_Client::FLAG_DRAFT]);
		} finally {
			$client->logout();
		}
		$events->dispatch(\OCA\Mail\Events\DraftSavedEvent::class, new \OCA\Mail\Events\DraftSavedEvent($account, $data, null));
		return [$account, $drafts, $uid];
	}
}

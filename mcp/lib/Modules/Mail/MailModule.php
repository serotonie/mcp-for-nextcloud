<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail;

use OCA\Mcp\Mcp\Tools\CatalogModule;
use OCA\Mcp\Mcp\Tools\AutomaticWrites;
use OCA\Mcp\Modules\Mail\Presentation\{MailGuideNotes, MailPlanRenderer};
use Psr\Container\ContainerInterface;

/** Mail discovery and lazy tool dispatch; plans and effects belong to their dedicated work classes. */
final class MailModule extends CatalogModule implements AutomaticWrites {
	/** Grant module of the tools. */
	public const MODULE = 'mail';

	public function __construct(private readonly ContainerInterface $services) {
		parent::__construct($services);
	}

	public function permitsAutomaticWrite(string $name, array $arguments, string $userId, array $plan): bool {
		if (!in_array($name, ['mail_set_flags', 'mail_move_message', 'mail_create_draft'], true)) {
			return false;
		}
		return $this->services->get(MailAutomaticPolicy::class)->allows($userId, $name, $arguments, $plan);
	}

	/** {@inheritDoc} */
	public static function catalog(): array { return MailToolCatalog::TOOLS; }

	/** {@inheritDoc} */
	public static function registration(): ?string { return MailRegistration::class; }

	/** {@inheritDoc} */
	public function guideNotes(): array { return MailGuideNotes::notes(); }

	/** {@inheritDoc} */
	public function renderPlan(string $tool, array $plan): ?string { return (new MailPlanRenderer())->render($tool, $plan); }
}

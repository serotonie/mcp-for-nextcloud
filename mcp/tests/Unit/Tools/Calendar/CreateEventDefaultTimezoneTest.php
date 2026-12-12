<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Calendar;

use Sabre\VObject\Reader;

final class CreateEventDefaultTimezoneTest extends CalendarTestCase {
	public function testUnsetPreferenceUsesZurich(): void {
		$item = self::json($this->call('calendar_create_event', [
			'calendar' => self::PERSONAL, 'summary' => 'Test',
			'start' => '2026-11-23T17:00:00Z', 'end' => '2026-11-23T19:00:00Z',
		]));
		$event = Reader::read($this->dav->calls[0][1][2])->VEVENT;
		self::assertSame('Europe/Zurich', $item['timeZone']);
		self::assertSame('20261123T180000', $event->DTSTART->getValue());
	}

	public function testConfiguredAndExplicitZonesOverrideFallback(): void {
		$this->creationTimezone = 'America/New_York';
		$args = ['calendar' => self::PERSONAL, 'summary' => 'Test',
			'start' => '2026-11-23T17:00:00Z', 'end' => '2026-11-23T19:00:00Z'];
		$configured = self::json($this->call('calendar_create_event', $args));
		$explicit = self::json($this->call('calendar_create_event', $args + ['timeZone' => 'Asia/Tokyo']));
		self::assertSame('America/New_York', $configured['timeZone']);
		self::assertSame('Asia/Tokyo', $explicit['timeZone']);
	}
}

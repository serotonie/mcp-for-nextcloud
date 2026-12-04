<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Recur\EventIterator;
use Sabre\VObject\Recur\NoInstancesException;
use Sabre\VObject\Settings;

/** Identifies an occurrence by its original RECURRENCE-ID, never by its moved start. */
final class Occurrence {
	public static function id(VEvent $event): string {
		$id = $event->{'RECURRENCE-ID'};
		if ($id === null) {
			throw new \LogicException('Occurrence has no recurrence ID');
		}
		$date = DateTimeImmutable::createFromInterface($id->getDateTime(new DateTimeZone('UTC')));
		return $id->hasTime()
			? $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z')
			: $date->format('Y-m-d');
	}

	/**
	 * Returns the existing override or a detached generated instance, without changing the calendar.
	 * @return array{event:VEvent, existing:bool}
	 */
	public static function find(VCalendar $calendar, string $identity): array {
		$stored = new StoredEvent(0, '', '', $calendar);
		$master = $stored->master();
		if ($master === null || !$stored->recurring()) {
			throw CalendarException::notFound();
		}
		$dates = new DateInput();
		$allDay = !$master->DTSTART->hasTime();
		if ($allDay !== $dates->isDateOnly($identity)) {
			throw new CalendarArgumentException(Translator::t('The occurrence ID must have the same date type as the series.'));
		}
		$target = $allDay ? $dates->day($identity, 'recurrenceId') : $dates->parse($identity, 'recurrenceId');
		if (isset($master->EXRULE) || isset($master->RDATE) || count($master->select('RRULE')) > 1) {
			throw CalendarException::blocked(Translator::t('This recurrence rule cannot be edited safely.'));
		}
		$override = null;
		$identities = [];
		$masterCount = 0;
		foreach ($calendar->select('VEVENT') as $event) {
			$id = $event->{'RECURRENCE-ID'};
			if ($id === null) {
				$masterCount++;
				continue;
			}
			if (isset($id['RANGE'])) {
				throw CalendarException::blocked(Translator::t('Editing this series with range overrides is not supported.'));
			}
			if ((string)$event->UID !== (string)$master->UID || $id->hasTime() === $allDay) {
				throw CalendarException::blocked(Translator::t('This series has inconsistent occurrence identities.'));
			}
			$instant = DateTimeImmutable::createFromInterface($id->getDateTime(new DateTimeZone('UTC')));
			$key = self::canonical($instant, $allDay);
			if (isset($identities[$key])) {
				throw CalendarException::blocked(Translator::t('This series has duplicate occurrence identities.'));
			}
			$identities[$key] = true;
			if ($instant == $target) {
				$override = $event;
			}
		}
		if ($masterCount !== 1) {
			throw CalendarException::blocked(Translator::t('This series has inconsistent occurrence identities.'));
		}
		if ($override !== null) {
			if (strtoupper((string)($override->STATUS ?? '')) === 'CANCELLED') {
				throw CalendarException::notFound();
			}
			return ['event' => $override, 'existing' => true];
		}

		$previous = Settings::$maxRecurrences;
		Settings::$maxRecurrences = -1;
		try {
			try {
				$iterator = new EventIterator($calendar, (string)$master->UID, new DateTimeZone('UTC'));
			} catch (NoInstancesException) {
				throw CalendarException::notFound();
			}
			$steps = 0;
			while ($iterator->valid()) {
				if (++$steps > EventExpander::MAX_ITERATIONS_PER_SERIES) {
					throw CalendarException::limit(\OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages::expansionLimit());
				}
				$event = $iterator->getEventObject();
				$start = DateTimeImmutable::createFromInterface($iterator->getDtStart());
				if (self::id($event) === self::canonical($target, $allDay)
					&& strtoupper((string)($event->STATUS ?? '')) !== 'CANCELLED') {
					return ['event' => $event, 'existing' => false];
				}
				if ($start > $target) {
					break;
				}
				$iterator->next();
			}
		} finally {
			Settings::$maxRecurrences = $previous;
		}
		throw CalendarException::notFound();
	}

	private static function canonical(DateTimeImmutable $date, bool $allDay): string {
		return $allDay ? $date->format('Y-m-d') : $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
	}
}

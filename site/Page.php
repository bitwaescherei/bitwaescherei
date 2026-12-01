<?php

class Page {
	private const EVENTS_URL = 'https://openki.net/api/0/json/events?after=now&limit=30&venue=jPtCMG4mFdwiQrpdv';
	private const REFRESH_AFTER = 6 * 3600; // cache counts as stale after 6 hours
	private const RETRY_AFTER = 600;        // after a failed fetch, wait 10 minutes

	// organizations that are not useful as the badge on the event card
	private const IGNORED_ORGS = ['Bwöschi', 'OFest20'];

	// Openki organization id => badge label, where the Openki short name isn't what we want to show
	private const VEREIN_LABELS = [
		'FdqzHpsmrk7szfCPc' => 'CCCZH', // "DoDoDo" on Openki
	];

	private string $cacheFile;
	public readonly array $t;

	public function __construct(public readonly string $lang = 'de') {
		date_default_timezone_set('Europe/Zurich');
		// the container image keeps it next to the PHP files, as its config dir is a volume
		$translations = __DIR__ . '/translations.ini';
		if (!file_exists($translations)) {
			$translations = __DIR__ . '/../config/translations.ini';
		}
		$this->t = parse_ini_file($translations, true)[$lang];

		$this->cacheFile = __DIR__ . '/../config/events.json';
		$this->refreshEventsIfStale();
	}

	private function refreshEventsIfStale(): void {
		if (time() - (int)@filemtime($this->cacheFile) < self::REFRESH_AFTER) {
			return;
		}
		if (!file_exists($this->cacheFile)) {
			$this->refreshEvents(); // first run: nothing to show yet, so wait for it
			return;
		}
		// otherwise refresh after the response has been sent, visitors get the old data
		register_shutdown_function(function () {
			ignore_user_abort(true);
			if (function_exists('fastcgi_finish_request')) {
				fastcgi_finish_request();
			}
			$this->refreshEvents();
		});
	}

	private function refreshEvents(): bool {
		$lock = fopen($this->cacheFile . '.lock', 'c+');
		if ($lock === false) {
			return false;
		}
		try {
			if (!flock($lock, LOCK_EX | LOCK_NB)) {
				return false; // another request is already refreshing
			}
			// re-check inside the lock, somebody may have just finished or just failed
			clearstatcache();
			if (time() - (int)@filemtime($this->cacheFile) < self::REFRESH_AFTER) {
				return true;
			}
			$lastTry = (int)stream_get_contents($lock);
			if (time() - $lastTry < self::RETRY_AFTER) {
				return false;
			}
			ftruncate($lock, 0);
			rewind($lock);
			fwrite($lock, (string)time());
			fflush($lock);

			$ch = curl_init(self::EVENTS_URL);
			curl_setopt_array($ch, [
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 3,
				CURLOPT_TIMEOUT        => 8,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_MAXREDIRS      => 3,
				CURLOPT_USERAGENT      => 'bitwaescherei.ch website (event list, refreshed every few hours)',
			]);
			$body = curl_exec($ch);
			$code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			if ($body === false || $code !== 200) {
				return false;
			}

			$data = json_decode($body, true)['data'] ?? null;
			if (!is_array($data)) {
				return false;
			}

			$events = [];
			foreach ($data as $e) {
				if (empty($e['title']) || empty($e['startLocal']) || empty($e['endLocal'])) {
					continue;
				}
				$events[] = [
					'title'       => $e['title'],
					'description' => self::htmlToText($e['description'] ?? ''),
					'url'         => $e['link'] ?? '',
					'verein'      => self::pickVerein($e),
					'startdate'   => $e['startLocal'],
					'enddate'     => $e['endLocal'],
				];
			}

			// atomic write, readers never see a half-written file
			$tmp = $this->cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
			if (file_put_contents($tmp, json_encode($events, JSON_UNESCAPED_UNICODE)) === false) {
				return false;
			}
			return rename($tmp, $this->cacheFile);
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	// Openki descriptions are user-written HTML, we only want plain text
	private static function htmlToText(string $html): string {
		$html = preg_replace('#</p>|<br\s*/?>#i', ' ', $html);
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = trim(preg_replace('/\s+/u', ' ', $text));
		// truncate to 500 characters (the /u flag counts characters, not bytes)
		return preg_replace('/^(.{500}).+$/su', '$1…', $text);
	}

	// first organization that isn't on the ignore list, e.g. "SGMK"
	private static function pickVerein(array $event): string {
		foreach ($event['organizations'] ?? [] as $org) {
			$name = self::VEREIN_LABELS[$org['id'] ?? ''] ?? $org['short'] ?? $org['name'] ?? '';
			if ($name !== '' && !in_array($name, self::IGNORED_ORGS, true)) {
				return $name;
			}
		}
		return 'Bwöschi';
	}

	// reads the cache and returns the upcoming events, escaped for output like the old DB values were
	private function loadOpenkiEvents(): array {
		$raw = @file_get_contents($this->cacheFile);
		$cached = $raw === false ? [] : (json_decode($raw, true) ?: []);
		$esc = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
		$now = new DateTimeImmutable();

		$events = [];
		foreach ($cached as $e) {
			try {
				$start = new DateTimeImmutable($e['startdate']);
				$end = new DateTimeImmutable($e['enddate']);
			} catch (Exception) {
				continue;
			}
			if ($end < $now) {
				continue; // ended since the last refresh
			}
			$events[] = [
				'title'       => $esc($e['title']),
				'description' => $esc($e['description']),
				'url'         => str_starts_with($e['url'] ?? '', 'https://') ? $esc($e['url']) : '',
				'verein'      => $esc($e['verein']),
				'startdate'   => $start,
				'enddate'     => $end,
			];
		}
		return $events;
	}

	public function getNextEvents($limit = 10) {
		$events = $this->loadOpenkiEvents();

		$this->addWeeklyEvents($events);

		// usort is stable, so events starting at the same time keep their order
		usort($events, fn($a, $b) => $a['startdate']->getTimestamp() <=> $b['startdate']->getTimestamp());
		$events = array_slice($events, 0, $limit);

		foreach ($events as &$event) {
			// an event ending at 00:00 belongs to the day before (Openki sends e.g. 19:00 to 00:00 next day)
			$lastMoment = $event['enddate']->format('H:i') === '00:00'
				? $event['enddate']->modify('-1 minute')
				: $event['enddate'];
			$event['multiday'] = $event['startdate']->format('Y-m-d') !== $lastMoment->format('Y-m-d');
			$event['startdate'] = $this->formatDate($event['startdate']);
			$event['enddate'] = $this->formatDate($event['enddate']);
		}
		unset($event);

		return $events;
	}

	private function addWeeklyEvents(&$events) {
		// $events holds the Openki events at this point, they take precedence
		$openki = $events;
		$builtin = [];

		$timestamp = (date('D') == 'Tue' ? strtotime('today') : strtotime('next tuesday'));
		$date = (new DateTimeImmutable())->setTimestamp($timestamp);
		$builtin[] = [
			"title" => "Openlab",
			"description" => $this->t['openlab_desc'],
			"verein" => "SGMK",
			"startdate" => $date->setTime(20, 0),
			"enddate" => $date->setTime(23, 30),
		];

		$timestamp = (date('D') == 'Wed' ? strtotime('today') : strtotime('next wednesday'));
		$date = (new DateTimeImmutable())->setTimestamp($timestamp);
		$builtin[] = [
			"title" => "ChaosTreff",
			"description" => $this->t['chaostreff_desc'],
			"verein" => "CCCZH",
			"startdate" => $date->setTime(19, 0),
			"enddate" => $date->setTime(22, 0),
		];

		$this->addDigiGesEvents($builtin);
		$this->addLugsEvents($builtin);

		// a built-in event is only a fallback: skip it if an Openki event overlaps its time slot
		foreach ($builtin as $b) {
			foreach ($openki as $o) {
				if ($o['startdate'] < $b['enddate'] && $o['enddate'] > $b['startdate']) {
					continue 2;
				}
			}
			$events[] = $b;
		}
	}

	private function addDigiGesEvents(&$events) {
		$timestamp = (date('D') == 'Thu' ? strtotime('today') : strtotime('next thursday'));
		$date = (new DateTimeImmutable())->setTimestamp($timestamp);

		// no meetup on the third thursday of the month ("Netzpolitischer Abend")
		if ((int)ceil($date->format('j') / 7) === 3) {
			return;
		}

		$events[] = [
			"title" => $this->t['digiges_title'],
			"description" => $this->t['digiges_desc'],
			"verein" => "DigiGes",
			"startdate" => $date->setTime(18, 0),
			"enddate" => $date->setTime(22, 0),
		];
	}

	private function addLugsEvents(&$events) {
		$today = date("Y-m-d");
		$thursday = new DateTimeImmutable('2024-02-15 19:15:00');
		while($thursday->format("Y-m-d") < $today) {
			$thursday = $thursday->add(DateInterval::createFromDateString('4 week'));
		}

		$friday = new DateTimeImmutable('2024-03-01 19:15:00');
		while($friday->format("Y-m-d") < $today) {
			$friday = $friday->add(DateInterval::createFromDateString('4 week'));
		}

		$nextEventDay = min($thursday, $friday);

		$events[] = [
			"title" => $this->t['lugs_title'],
			"description" => $this->t['lugs_desc'],
			"verein" => "LUGS",
			"startdate" => $nextEventDay->setTime(19, 15),
			"enddate" => $nextEventDay->setTime(20, 45),
		];
	}

	private const WEEKDAYS = [
		'de' => [1 => 'Mo.', 'Di.', 'Mi.', 'Do.', 'Fr.', 'Sa.', 'So.'],
		'en' => [1 => 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
	];

	private const MONTHS = [
		'de' => [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
		'en' => [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
	];

	// e.g. "Mo. 5. Januar 2026 19:00 Uhr" or "Mon 5 January 2026 19:00"
	private function formatDate(DateTimeInterface $date): string {
		return self::WEEKDAYS[$this->lang][(int)$date->format('N')] . ' '
			. $date->format('j') . ($this->lang === 'de' ? '. ' : ' ')
			. self::MONTHS[$this->lang][(int)$date->format('n')] . ' '
			. $date->format('Y H:i') . $this->t['time_suffix'];
	}
}
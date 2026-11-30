<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 TodoFolder contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TodoFolder\Service;

/**
 * Pull a JSON object out of whatever the model actually answered.
 *
 * Even with response_format=json_object, gateways and self-hosted servers happily return
 * "Here is the JSON:" followed by a fenced block, two objects in a row, trailing commas, or a
 * truncated object because the context ran out. None of that means the analysis is unusable, so
 * this class tries increasingly forgiving readings instead of failing the task.
 */
class JsonRepair {
	/**
	 * @return array<string, mixed>|null
	 */
	public static function extract(string $text): ?array {
		$text = trim(str_replace("\u{FEFF}", '', $text));
		if ($text === '') {
			return null;
		}

		// 1. The whole thing is already an object.
		$direct = self::decode($text);
		if ($direct !== null) {
			return $direct;
		}

		// 2. A fenced block somewhere in the answer.
		if (preg_match('/```(?:json|JSON)?\s*(.+?)\s*```/s', $text, $m) === 1) {
			$fenced = self::decode($m[1]);
			if ($fenced !== null) {
				return $fenced;
			}
		}

		// 3. Slice from the first "{" to the matching "}" (string-aware), which drops any
		//    prose before or after the object and stops at the first complete object.
		$sliced = self::firstBalancedObject($text);
		if ($sliced !== null) {
			$decoded = self::decode($sliced);
			if ($decoded !== null) {
				return $decoded;
			}
		}

		// 4. The same slice, but closed by hand: a truncated tail usually only misses the
		//    closing braces, and the fields before the cut are still true.
		if ($sliced !== null) {
			$repaired = self::closeTruncated($sliced);
			if ($repaired !== null) {
				$decoded = self::decode($repaired);
				if ($decoded !== null) {
					return $decoded;
				}
			}
		}

		// 5. Last resort: from the first "{" to the last "}", with trailing commas removed.
		$start = strpos($text, '{');
		$end = strrpos($text, '}');
		if ($start !== false && $end !== false && $end > $start) {
			$tail = substr($text, $start, $end - $start + 1);
			$decoded = self::decode(self::dropTrailingCommas($tail));
			if ($decoded !== null) {
				return $decoded;
			}
		}

		return null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function decode(string $candidate): ?array {
		$candidate = self::dropTrailingCommas(trim($candidate));
		if ($candidate === '') {
			return null;
		}
		try {
			$decoded = json_decode($candidate, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		return is_array($decoded) ? $decoded : null;
	}

	private static function dropTrailingCommas(string $json): string {
		// ,} or ,] possibly with whitespace between — invalid JSON, common model slip.
		return preg_replace('/,\s*([}\]])/', '$1', $json) ?? $json;
	}

	/**
	 * The first balanced {...} in the text, ignoring braces inside strings.
	 */
	private static function firstBalancedObject(string $text): ?string {
		$start = strpos($text, '{');
		if ($start === false) {
			return null;
		}
		$depth = 0;
		$inString = false;
		$escaped = false;
		$length = strlen($text);
		for ($i = $start; $i < $length; $i++) {
			$char = $text[$i];
			if ($inString) {
				if ($escaped) {
					$escaped = false;
				} elseif ($char === '\\') {
					$escaped = true;
				} elseif ($char === '"') {
					$inString = false;
				}
				continue;
			}
			if ($char === '"') {
				$inString = true;
			} elseif ($char === '{') {
				$depth++;
			} elseif ($char === '}') {
				$depth--;
				if ($depth === 0) {
					return substr($text, $start, $i - $start + 1);
				}
			}
		}
		// Unbalanced: give back the head so the caller can try to close it.
		return substr($text, $start);
	}

	/**
	 * Close an object the model cut off mid-answer: drop a dangling partial key or value,
	 * then append the missing braces and brackets.
	 */
	private static function closeTruncated(string $fragment): ?string {
		$fragment = rtrim($fragment);
		if ($fragment === '' || $fragment[0] !== '{') {
			return null;
		}
		// Cut back to the last complete pair: the last "," or "}" that closes a member.
		$cut = max((int)strrpos($fragment, ','), (int)strrpos($fragment, '}'));
		if ($cut <= 0) {
			return null;
		}
		$fragment = substr($fragment, 0, $cut);
		$fragment = self::dropTrailingCommas($fragment);

		$stack = [];
		$inString = false;
		$escaped = false;
		$length = strlen($fragment);
		for ($i = 0; $i < $length; $i++) {
			$char = $fragment[$i];
			if ($inString) {
				if ($escaped) {
					$escaped = false;
				} elseif ($char === '\\') {
					$escaped = true;
				} elseif ($char === '"') {
					$inString = false;
				}
				continue;
			}
			if ($char === '"') {
				$inString = true;
			} elseif ($char === '{' || $char === '[') {
				$stack[] = $char;
			} elseif ($char === '}' || $char === ']') {
				array_pop($stack);
			}
		}
		$closing = '';
		foreach (array_reverse($stack) as $open) {
			$closing .= $open === '{' ? '}' : ']';
		}
		return $fragment . $closing;
	}
}

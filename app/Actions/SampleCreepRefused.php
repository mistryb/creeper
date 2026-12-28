<?php

namespace App\Actions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Thrown when a sample creep will not be run because a limit has been hit.
 *
 * Says which one, so the page can tell the visitor something true and Umami
 * can tell us which limit is turning people away.
 */
class SampleCreepRefused extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly string $limit,
        public readonly string $website,
    ) {
        parent::__construct($message);
    }

    /** This visitor has had their share for the day. */
    public static function visitor(string $website): self
    {
        return new self('That is all the free creeps for today. Sign up to get one every morning.', 'visitor', $website);
    }

    /** The whole install has run as many as it will pay for today. */
    public static function day(string $website): self
    {
        return new self('Every free creep for today has been taken. Come back tomorrow, or sign up to get your own.', 'day', $website);
    }

    /** Too many are being written at this moment. */
    public static function busy(string $website): self
    {
        return new self('A few other people are being creeped right now. Try again in a minute.', 'busy', $website);
    }

    /**
     * Expected, and frequent under abuse, so never worth a log line.
     */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'limit' => $this->limit,
            'website' => $this->website,
        ], 429);
    }
}

<?php
declare(strict_types=1);

final class EventBus
{
    /** @var array<string, list<callable>> */
    private static $listeners = [];

    public static function on(string $event, callable $listener): void
    {
        self::$listeners[$event][] = $listener;
    }

    /**
     * @param $payload
     * @return mixed mutated payload
     */
    public static function emit(string $event, $payload = null)
    {
        if (empty(self::$listeners[$event])) {
            return $payload;
        }
        foreach (self::$listeners[$event] as $listener) {
            $payload = $listener($payload);
        }
        return $payload;
    }

    /**
     * Runs $fn with no listeners on $events, then restores exactly the listeners those events had before
     * (listeners added to them inside $fn are dropped). Other events are untouched.
     *
     * @param list<string> $events
     * @return mixed what $fn returns
     */
    public static function without(array $events, callable $fn)
    {
        $saved = [];
        foreach ($events as $event) {
            $event = (string)$event;
            $saved[$event] = self::$listeners[$event] ?? null;
            unset(self::$listeners[$event]);
        }
        try {
            return $fn();
        } finally {
            foreach ($saved as $event => $listeners) {
                if ($listeners === null) {
                    unset(self::$listeners[$event]);
                } else {
                    self::$listeners[$event] = $listeners;
                }
            }
        }
    }
}

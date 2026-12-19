<?php

namespace App\Service;

/**
 * The death screen's words, game data in admin_settings: a lead (the
 * scene), the practical paragraphs (one per line), then a last word that
 * depends on the rank: one below FATE_RANK, another from it on. An empty
 * lead keeps the screen's built-in text.
 */
final class DeathScreenTextService
{
    public const LEAD = 'death_screen_lead';
    public const GUIDE = 'death_screen_guide';
    public const FATE_LOW = 'death_screen_fate_low';
    public const FATE_HIGH = 'death_screen_fate_high';
    public const FATE_RANK = 'death_screen_fate_rank';

    public function __construct(private AdminSettingsService $settings = new AdminSettingsService())
    {
    }

    /**
     * The words for a dead of this rank, or null when no lead is set.
     *
     * @return array{lead: string, guide: list<string>, fate: string}|null
     */
    public function forRank(int $rank): ?array
    {
        $lead = trim($this->settings->get(self::LEAD));
        if ($lead === '') {
            return null;
        }
        $high = $rank >= (int) $this->settings->get(self::FATE_RANK, '0');

        return [
            'lead' => $lead,
            'guide' => array_values(array_filter(array_map('trim', explode("\n", $this->settings->get(self::GUIDE))), fn (string $line) => $line !== '')),
            'fate' => trim($this->settings->get($high ? self::FATE_HIGH : self::FATE_LOW)),
        ];
    }

    /** @param array<string, string> $values by key */
    public function save(array $values): void
    {
        foreach ([self::LEAD, self::GUIDE, self::FATE_LOW, self::FATE_HIGH, self::FATE_RANK] as $key) {
            if (array_key_exists($key, $values)) {
                $this->settings->set($key, $key === self::FATE_RANK ? (string) max(0, (int) $values[$key]) : trim(str_replace("\r", '', $values[$key])));
            }
        }
    }
}

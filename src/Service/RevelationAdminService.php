<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class RevelationAdminService
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    /** @return array<int,array<string,mixed>> */
    public static function catalogue(int $god): array
    {
        return CultService::db()->fetchAllAssociativeIndexed(
            'SELECT id, title, threshold, display_order, published
               FROM cult_revelations WHERE god_id=? ORDER BY display_order, id', [$god]
        );
    }

    /** @return array<string,mixed>|false */
    public static function find(int $god, int $id): array|false
    {
        return CultService::db()->fetchAssociative(
            'SELECT title, body, threshold, display_order, published, image_alt
               FROM cult_revelations WHERE god_id=? AND id=?', [$god, $id]
        );
    }

    /** @return array<string,mixed>|false */
    public static function illustration(int $god, int $id): array|false
    {
        return CultService::db()->fetchAssociative(
            'SELECT image_mime, illustration FROM cult_revelations
              WHERE god_id=? AND id=? AND illustration IS NOT NULL', [$god, $id]
        );
    }

    /** @param array<string,mixed> $input */
    public static function save(int $god, int $id, array $input, ?string $image = null): int
    {
        $title = trim((string) ($input['title'] ?? ''));
        $body = trim((string) ($input['body'] ?? ''));
        $alt = trim((string) ($input['image_alt'] ?? ''));
        $threshold = filter_var($input['threshold'] ?? null, FILTER_VALIDATE_INT);
        $order = filter_var($input['display_order'] ?? null, FILTER_VALIDATE_INT);
        if ($title === '' || $body === '' || mb_strlen($title) > 160 || mb_strlen($body) > 15000) {
            throw new InvalidArgumentException('Renseignez le titre (160 caractères maximum) et le récit (15 000 caractères maximum).');
        }
        if ($order === false || $order < 0 || $order > 999999) {
            throw new InvalidArgumentException('La position doit être comprise entre 0 et 999 999.');
        }
        if ($image !== null && isset($input['remove_image'])) {
            throw new InvalidArgumentException('Choisissez entre remplacer et retirer l’illustration.');
        }
        $media = [];
        if ($image !== null) {
            $media = ['image_mime'=>self::validateImage($image), 'illustration'=>$image];
        } elseif (isset($input['remove_image'])) {
            $media = ['image_mime'=>null, 'illustration'=>null];
        }

        return CultService::db()->transactional(static function (Connection $db) use (
            $god, $id, $title, $body, $alt, $threshold, $order, $media
        ): int {
            ChoirAccessService::lock();
            $existing = $id ? self::find($god, $id) : false;
            if (!CultService::isGod($god) || ($id && !$existing)) {
                throw new InvalidArgumentException('Divinité ou anecdote introuvable.');
            }
            $limits = PantheonSettingsService::all();
            $unchanged = $existing && $threshold === (int) $existing['threshold'];
            if ($threshold === false || (!$unchanged && ($threshold < $limits['floor'] || $threshold > $limits['cap']))) {
                throw new InvalidArgumentException('Le seuil doit être compris entre les bornes d’affinité du Panthéon.');
            }
            $hasImage = $media ? isset($media['illustration']) : isset($existing['image_alt']);
            if ($hasImage && ($alt === '' || mb_strlen($alt) > 255)) {
                throw new InvalidArgumentException('Décrivez l’illustration en 255 caractères maximum.');
            }
            $data = $media + [
                'title'=>$title, 'body'=>$body, 'threshold'=>$threshold, 'display_order'=>$order,
                'image_alt'=>$hasImage ? $alt : null,
            ];
            if ($id) {
                $db->update('cult_revelations', $data, ['id'=>$id, 'god_id'=>$god]);
                if ($existing['published'] && $threshold < (int) $existing['threshold']) {
                    RevelationService::unlock($god, revelation:$id);
                }
            } else {
                $db->insert('cult_revelations', ['god_id'=>$god] + $data);
                $id = (int) $db->lastInsertId();
            }
            (new AuditService())->addAuditLog("Révélation #$id enregistrée pour le culte #$god, seuil $threshold, position $order.");
            return $id;
        });
    }

    public static function publish(int $god, int $id, bool $publish): void
    {
        CultService::db()->transactional(static function (Connection $db) use ($god, $id, $publish): void {
            ChoirAccessService::lock();
            if (!CultService::isGod($god) || !self::find($god, $id)) {
                throw new InvalidArgumentException('Divinité ou anecdote introuvable.');
            }
            $db->update('cult_revelations', ['published'=>(int) $publish], ['id'=>$id, 'god_id'=>$god]);
            if ($publish) {
                RevelationService::unlock($god, revelation:$id);
            }
            $status = $publish ? 'publiée' : 'retirée de la diffusion';
            (new AuditService())->addAuditLog("Révélation #$id $status pour le culte #$god.");
        });
    }

    private static function validateImage(string $image): string
    {
        if ($image === '' || strlen($image) > self::MAX_BYTES) {
            throw new InvalidArgumentException('L’illustration doit peser au maximum 2 Mo.');
        }
        $info = @getimagesizefromstring($image);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $info[0] > 4096 || $info[1] > 4096 || $info[0] * $info[1] > 10000000
            || !@imagecreatefromstring($image)) {
            throw new InvalidArgumentException('Choisissez une image JPEG, PNG ou WebP valide de 10 mégapixels maximum et 4 096 pixels par côté au plus.');
        }
        return $info['mime'];
    }
}

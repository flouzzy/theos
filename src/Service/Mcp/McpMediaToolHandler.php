<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\Cohort;
use App\Entity\Course;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Curated MCP media tools for academie.lerocher.fr.
 * Strictly scoped to cover image replacement for courses and cohorts with MIME/GD sanitization.
 */
final class McpMediaToolHandler
{
    private const BASE_URL = 'https://academie.lerocher.fr';
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const MAX_BASE64_LENGTH = 7_000_000;
    private const MIN_DIMENSION = 100;
    private const MAX_DIMENSION = 6000;
    private const MAX_PIXELS = 25_000_000;

    /** @var array<string, string> */
    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function setCourseCover(array $args): array
    {
        $courseId = (int) ($args['course_id'] ?? 0);
        if ($courseId <= 0) {
            return ['ok' => false, 'error' => 'course_id invalide (entier >= 1 requis).'];
        }

        $course = $this->em->getRepository(Course::class)->find($courseId);
        if (!$course instanceof Course) {
            return ['ok' => false, 'error' => sprintf('Cours #%d introuvable.', $courseId)];
        }

        $stored = $this->storeCoverImage($args, 'course', $course->getSlug() ?? 'course');
        if (!$stored['ok']) {
            return ['ok' => false, 'error' => $stored['error']];
        }

        $previousImage = $course->getImage();
        $course->setImage($stored['relative_path']);
        $this->em->flush();

        $this->deleteOldCoverIfUnused($previousImage, 'uploads/course/', Course::class, $course->getId());

        return [
            'ok' => true,
            'data' => [
                'course_id' => $course->getId(),
                'slug' => $course->getSlug(),
                'status' => $course->getStatus(),
                'image_url' => self::BASE_URL . '/' . $stored['relative_path'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function setCohortCover(array $args): array
    {
        $cohortId = (int) ($args['cohort_id'] ?? 0);
        if ($cohortId <= 0) {
            return ['ok' => false, 'error' => 'cohort_id invalide (entier >= 1 requis).'];
        }

        $cohort = $this->em->getRepository(Cohort::class)->find($cohortId);
        if (!$cohort instanceof Cohort) {
            return ['ok' => false, 'error' => sprintf('Cohorte #%d introuvable.', $cohortId)];
        }

        $stored = $this->storeCoverImage($args, 'cohort', $cohort->getSlug() ?? 'cohort');
        if (!$stored['ok']) {
            return ['ok' => false, 'error' => $stored['error']];
        }

        $previousImage = $cohort->getImage();
        $cohort->setImage($stored['relative_path']);
        $this->em->flush();

        $this->deleteOldCoverIfUnused($previousImage, 'uploads/cohort/', Cohort::class, $cohort->getId());

        return [
            'ok' => true,
            'data' => [
                'cohort_id' => $cohort->getId(),
                'slug' => $cohort->getSlug(),
                'status' => $cohort->getStatus(),
                'image_url' => self::BASE_URL . '/' . $stored['relative_path'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: true, relative_path: string}|array{ok: false, error: string}
     */
    private function storeCoverImage(array $args, string $subdir, string $defaultSlug): array
    {
        $declaredMime = trim((string) ($args['mime_type'] ?? ''));
        if (!array_key_exists($declaredMime, self::ALLOWED_MIMES)) {
            return ['ok' => false, 'error' => 'mime_type non autorisé. Valeurs acceptées : image/jpeg, image/png, image/webp.'];
        }

        $decoded = $this->decodeAndValidateImage((string) ($args['image_base64'] ?? ''), $declaredMime);
        if (!$decoded['ok']) {
            return ['ok' => false, 'error' => $decoded['error']];
        }

        $uploadDir = $this->projectDir . '/public/uploads/' . $subdir;
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            return ['ok' => false, 'error' => 'Impossible de créer le dossier de stockage des couvertures.'];
        }

        $reencoded = $this->reencodeCleanImage($decoded['bytes'], $decoded['mime']);
        $bytesToWrite = $reencoded !== null ? $reencoded['bytes'] : $decoded['bytes'];
        $ext = $reencoded !== null ? $reencoded['ext'] : self::ALLOWED_MIMES[$decoded['mime']];

        $baseSlug = $this->buildSafeBasename($defaultSlug, isset($args['filename']) ? (string) $args['filename'] : null);
        $targetFilename = sprintf('%s-%s.%s', $baseSlug, bin2hex(random_bytes(4)), $ext);
        $targetPath = $uploadDir . '/' . $targetFilename;

        if (@file_put_contents($targetPath, $bytesToWrite) === false) {
            return ['ok' => false, 'error' => 'Erreur lors de l\'écriture du fichier couverture sur le serveur.'];
        }

        return ['ok' => true, 'relative_path' => 'uploads/' . $subdir . '/' . $targetFilename];
    }

    /**
     * @return array{ok: true, bytes: string, mime: string}|array{ok: false, error: string}
     */
    private function decodeAndValidateImage(string $rawBase64, string $declaredMime): array
    {
        $clean = preg_replace('/\s+/', '', trim($rawBase64)) ?? '';
        if ($clean === '') {
            return ['ok' => false, 'error' => 'image_base64 est obligatoire.'];
        }
        if (strlen($clean) > self::MAX_BASE64_LENGTH) {
            return ['ok' => false, 'error' => 'L\'image dépasse la limite maximale autorisée de 5 Mo.'];
        }

        $binary = base64_decode($clean, true);
        if (!is_string($binary) || $binary === '') {
            return ['ok' => false, 'error' => 'image_base64 invalide (décodage strict échoué).'];
        }
        if (strlen($binary) > self::MAX_BYTES) {
            return ['ok' => false, 'error' => 'L\'image dépasse la limite maximale autorisée de 5 Mo.'];
        }

        $detectedMime = $this->detectRealMimeType($binary);
        if ($detectedMime === null || !array_key_exists($detectedMime, self::ALLOWED_MIMES)) {
            return ['ok' => false, 'error' => 'Type de fichier réel non autorisé. Seuls JPEG, PNG et WebP sont acceptés.'];
        }
        if ($detectedMime !== $declaredMime) {
            return ['ok' => false, 'error' => sprintf('Incohérence MIME : déclaré "%s", détecté "%s".', $declaredMime, $detectedMime)];
        }

        $info = @getimagesizefromstring($binary);
        if (!is_array($info) || !isset($info[0], $info[1])) {
            return ['ok' => false, 'error' => 'Le contenu décodé n\'est pas une image valide.'];
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width < self::MIN_DIMENSION || $height < self::MIN_DIMENSION) {
            return ['ok' => false, 'error' => sprintf('Dimensions trop petites (%dx%d px, minimum %dx%d px).', $width, $height, self::MIN_DIMENSION, self::MIN_DIMENSION)];
        }
        if ($width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION || ($width * $height) > self::MAX_PIXELS) {
            return ['ok' => false, 'error' => sprintf('Dimensions excessives (%dx%d px, maximum %d px par côté).', $width, $height, self::MAX_DIMENSION)];
        }

        return ['ok' => true, 'bytes' => $binary, 'mime' => $detectedMime];
    }

    private function detectRealMimeType(string $binary): ?string
    {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = finfo_buffer($finfo, $binary);
                finfo_close($finfo);
                if (is_string($mime) && $mime !== '') {
                    return $mime;
                }
            }
        }

        $info = @getimagesizefromstring($binary);

        return is_array($info) && isset($info['mime']) ? (string) $info['mime'] : null;
    }

    /**
     * Re-encodes image via GD to strip EXIF/metadata and normalize to WebP.
     *
     * @return array{bytes: string, ext: string}|null
     */
    private function reencodeCleanImage(string $binary, string $mime): ?array
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }

        $img = @imagecreatefromstring($binary);
        if ($img === false) {
            return null;
        }

        if ($mime === 'image/png' || $mime === 'image/webp') {
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }

        ob_start();
        $ext = 'webp';
        $ok = function_exists('imagewebp') && @imagewebp($img, null, 88);
        if (!$ok) {
            ob_end_clean();
            ob_start();
            $ext = self::ALLOWED_MIMES[$mime];
            $ok = match ($mime) {
                'image/png' => function_exists('imagepng') && @imagepng($img, null, 6),
                default => function_exists('imagejpeg') && @imagejpeg($img, null, 88),
            };
        }
        $bytes = ob_get_clean();
        imagedestroy($img);

        if (!$ok || !is_string($bytes) || $bytes === '') {
            return null;
        }

        return ['bytes' => $bytes, 'ext' => $ext];
    }

    private function buildSafeBasename(string $slug, ?string $optionalFilename): string
    {
        $slugger = new AsciiSlugger('fr');
        $raw = $slug;
        if ($optionalFilename !== null && trim($optionalFilename) !== '') {
            $stem = pathinfo(trim($optionalFilename), PATHINFO_FILENAME);
            if ($stem !== '') {
                $raw = $stem;
            }
        }
        $clean = mb_strtolower($slugger->slug($raw)->toString(), 'UTF-8');
        $clean = trim($clean, '-');

        return mb_substr($clean !== '' ? $clean : 'cover', 0, 80);
    }

    private function deleteOldCoverIfUnused(?string $previousImage, string $allowedPrefix, string $entityClass, ?int $currentId): void
    {
        if ($previousImage === null) {
            return;
        }
        $normalized = ltrim($previousImage, '/');
        if (!str_starts_with($normalized, $allowedPrefix)) {
            return;
        }

        $basename = basename($normalized);
        if ($basename === '') {
            return;
        }

        $otherCount = (int) $this->em->getRepository($entityClass)->createQueryBuilder('x')
            ->select('COUNT(x.id)')
            ->where('x.image = :img')
            ->andWhere('x.id != :id')
            ->setParameter('img', $previousImage)
            ->setParameter('id', $currentId ?? 0)
            ->getQuery()
            ->getSingleScalarResult();

        if ($otherCount > 0) {
            return;
        }

        $fullPath = $this->projectDir . '/public/' . $allowedPrefix . $basename;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}

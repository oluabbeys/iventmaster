<?php

namespace Drupal\invitation_qr\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\webform\WebformSubmissionInterface;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;

/**
 * Core service for Invitation QR module.
 *
 * Twilio sending strategy (WhatsApp Card templates):
 *  1. Send approved Card template via MessagingServiceSid + ContentSid + ContentVariables.
 *  2. Immediately send stamped card image as a free-form MediaUrl message
 *     (works because template just opened the 24hr session window).
 *
 * Key points:
 *  - Card templates MUST use MessagingServiceSid, not From.
 *  - No Body parameter when sending ContentSid (WhatsApp rejects it).
 *  - ContentVariables JSON manually URL-encoded (not double-encoded).
 *  - Empty variable values replaced with '-'.
 *  - saveSubmissionField always includes property='' and delta=0.
 *  - Date formatted as DD-MM-YYYY.
 */
class InvitationQrService {

  const QUEUE_NAME      = 'invitation_qr_stamping';
  const SEND_QUEUE_NAME = 'invitation_qr_sending';

  protected FileRepositoryInterface $fileRepository;
  protected FileSystemInterface $fileSystem;
  protected EntityTypeManagerInterface $entityTypeManager;
  protected ConfigFactoryInterface $configFactory;
  protected $logger;
  protected QueueFactory $queueFactory;

  public function __construct(
    FileRepositoryInterface $fileRepository,
    FileSystemInterface $fileSystem,
    EntityTypeManagerInterface $entityTypeManager,
    ConfigFactoryInterface $configFactory,
    LoggerChannelFactoryInterface $loggerFactory,
    QueueFactory $queueFactory
  ) {
    $this->fileRepository    = $fileRepository;
    $this->fileSystem        = $fileSystem;
    $this->entityTypeManager = $entityTypeManager;
    $this->configFactory     = $configFactory;
    $this->logger            = $loggerFactory->get('invitation_qr');
    $this->queueFactory      = $queueFactory;
  }

  // ── Queue ──────────────────────────────────────────────────────────────────

  public function queueSubmission(int $submissionId): void {
    $queue = $this->queueFactory->get(self::QUEUE_NAME);
    $queue->createItem(['submission_id' => $submissionId]);
    $this->logger->info('Queued QR job for submission @sid.', ['@sid' => $submissionId]);
  }

  public function queueAllForNode(int $nodeId): int {
    // Same guest set as the Guest List: own + extra webforms, physical only.
    $count = 0;
    foreach (array_keys($this->getSubmissionsForNode($nodeId)) as $sid) {
      $this->queueSubmission((int) $sid);
      $count++;
    }
    return $count;
  }

  public function queueAllUnprocessed(string $webformId): int {
    $processed = \Drupal::database()->select('webform_submission_data', 'wsd')
      ->fields('wsd', ['sid'])
      ->condition('wsd.name', 'guest_token')
      ->condition('wsd.value', '', '<>')
      ->execute()
      ->fetchCol();

    $query = $this->entityTypeManager->getStorage('webform_submission')
      ->getQuery()
      ->condition('webform_id', $webformId)
      ->accessCheck(FALSE);

    if (!empty($processed)) {
      $query->condition('sid', $processed, 'NOT IN');
    }

    $sids  = $query->execute();
    $count = 0;
    foreach ($sids as $sid) {
      $this->queueSubmission((int) $sid);
      $count++;
    }
    return $count;
  }

  // ── Main processing pipeline ───────────────────────────────────────────────

  public function processSubmission(WebformSubmissionInterface $submission): void {
    $config = $this->configFactory->get('invitation_qr.settings');
    $data   = $submission->getData();

    // Virtual participants never get a QR code or access card.
    if (!self::isPhysicalParticipant($data)) {
      $this->logger->info('Submission @sid skipped — virtual participant.', ['@sid' => $submission->id()]);
      return;
    }

    // 1. Token.
    $token = !empty($data['guest_token'])
      ? $data['guest_token']
      : $this->generateToken($data['phone_number'] ?? '', $submission->uuid());
    $this->saveSubmissionField($submission, 'guest_token', $token);

    // 2. QR PNG.
    $verifyUrl = \Drupal::request()->getSchemeAndHttpHost() . '/verify-guest?token=' . $token;
    $qrSize    = (int) ($config->get('qr_size') ?: 150);
    $qrPngData = $this->generateQrPng($verifyUrl, $qrSize);

    $qrDir = 'public://invitation-qrcodes';
    $this->fileSystem->prepareDirectory($qrDir, FileSystemInterface::CREATE_DIRECTORY);
    $qrFile = $this->fileRepository->writeData(
      $qrPngData,
      $qrDir . '/qr-' . $token . '.png',
      FileSystemInterface::EXISTS_REPLACE
    );
    $qrFile->setPermanent();
    $qrFile->save();
    // Persist the bare QR file id regardless of whether either card image
    // exists — this is the fallback media for nodes with no access_card
    // image (send the raw QR itself) and is resolvable via the
    // 'qr_code_url' token for templates that want it directly.
    $this->saveSubmissionField($submission, 'qr_fid', $qrFile->id());

    // 3. Parent node.
    $node = $this->findParentNode($submission);
    if (!$node) {
      throw new \RuntimeException('No parent Invitation node found for submission ' . $submission->id());
    }

    // Per-event "download only" mode: cards are stamped as usual but nothing
    // is ever sent to Twilio for this event.
    $downloadOnly = $this->isDownloadOnly((int) $node->id());

    // 4. Stamp INVITATION CARD (name only).
    // Guard: if already sent (twilio_sent=yes), skip re-stamping to protect
    // against the node invitation card image being changed after sending.
    $alreadySent = \Drupal::database()->select('webform_submission_data', 'w')
      ->fields('w', ['value'])
      ->condition('sid', $submission->id())
      ->condition('name', 'twilio_sent')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute()
      ->fetchField();

    // Stamping (image-dependent) and sending (image-independent) are
    // deliberately decoupled below. Whether or not this node has an
    // invitation card image, the guest still gets an invitation — the
    // Twilio Content Template resolved in sendInvitationCard() carries its
    // own approved image (or is text-only); the stamped/raw card URL is
    // only relevant to templates that explicitly reference it as a media
    // variable, or to the legacy free-form fallback.
    $invCardField  = $config->get('invitation_card_field') ?: 'field_invitation_card';
    $invCardUrl    = '';
    $hasInvCardImg = $node->hasField($invCardField) && !$node->get($invCardField)->isEmpty();

    if (!$alreadySent && $hasInvCardImg) {
      $invCardFile = $node->get($invCardField)->entity;
      if ($invCardFile) {
        if ($config->get('name_enabled') && !empty(self::guestName($data))) {
          // Name overlay wanted — stamp the guest's name onto the card.
          $stampedInvData = $this->stampInvitationCard(
            $invCardFile->getFileUri(),
            self::guestName($data),
            $config
          );

          $stampedDir = 'public://invitation-stamped';
          $this->fileSystem->prepareDirectory($stampedDir, FileSystemInterface::CREATE_DIRECTORY);
          // Include timestamp in filename so re-stamps are never served from
          // browser or CDN cache — each re-stamp produces a unique file URL.
          // (Mirrors the same fix already applied to access cards below.)
          $invFilename = 'stamped-inv-' . $token . '-' . time() . '.png';
          $stampedInvFile = $this->fileRepository->writeData(
            $stampedInvData,
            $stampedDir . '/' . $invFilename,
            FileSystemInterface::EXISTS_REPLACE
          );
          $stampedInvFile->setPermanent();
          $stampedInvFile->save();
          $this->saveSubmissionField($submission, 'stamped_card_fid', $stampedInvFile->id());
          $invCardUrl = $this->getAbsoluteFileUrl($stampedInvFile->getFileUri());

          $this->logger->info('Invitation card stamped for submission @sid.', ['@sid' => $submission->id()]);
        }
        else {
          // Card image exists but no per-guest overlay is needed — use the
          // uploaded card as-is (no stamping required for this node).
          $invCardUrl = $this->getAbsoluteFileUrl($invCardFile->getFileUri());
        }
      }
    }
    elseif ($alreadySent) {
      $this->logger->info('Invitation card already sent for sid=@sid — skipping re-stamp to preserve original.', ['@sid' => $submission->id()]);
    }

    // Auto-send if enabled in settings (checkbox) — runs regardless of
    // whether this node has an invitation card image at all. Nodes with no
    // card rely entirely on the resolved Twilio Content Template (its own
    // approved image, or text-only) plus the guest-name variable.
    // Uses the queue-based idempotent send so:
    //  - State is set to 'sending' before the Twilio call
    //  - Double-send is blocked if queue runs twice
    //  - Submissions table shows correct three-state badge
    //  - Failed sends reset to 'unsent' for manual retry
    if ($downloadOnly && !$alreadySent && $config->get('twilio_enabled')) {
      $this->logger->info('Auto-send: skipped for sid=@sid — event is download-only.', ['@sid' => $submission->id()]);
    }
    if (!$downloadOnly && !$alreadySent && $config->get('twilio_enabled')) {
      $phone = $data['phone_number'] ?? '';
      if ($phone) {
        $queued = $this->queueInvitationSend((int) $submission->id());
        if ($queued) {
          // Process immediately — we are already inside a queue worker
          // (stamping queue), so we call sendInvitationCard directly here
          // rather than nesting a second queue drain.
          $dataWithSid = array_merge($data, ['sid' => $submission->id()]);
          $sent = $this->sendInvitationCard(
            $phone,
            self::guestName($data),
            $invCardUrl,
            $node,
            $config,
            $dataWithSid
          );
          if ($sent) {
            $this->saveSubmissionField($submission, 'twilio_sent', 'yes');
            // Clear the sending lock — DB flag is now ground truth.
            \Drupal::state()->delete($this->invSendStateKey((int) $submission->id()));
            $this->logger->info('Auto-send: invitation sent for sid=@sid.', ['@sid' => $submission->id()]);
          }
          else {
            // Reset to unsent so admin can retry manually from the table.
            $this->resetInvSendState((int) $submission->id());
            $this->logger->error('Auto-send: invitation failed for sid=@sid — reset to unsent.', ['@sid' => $submission->id()]);
          }
        }
        else {
          // Already sent or sending — skip silently (idempotency).
          $this->logger->info('Auto-send: skipped for sid=@sid (already sent or in progress).', ['@sid' => $submission->id()]);
        }
      }
    }

    // 5. Stamp ACCESS CARD (QR only). Never auto-sent.
    // Guard: if access_card_fid already exists on this submission, skip
    // re-stamping. This protects against the node's access card image being
    // changed after initial stamping — re-running the queue would otherwise
    // overwrite the original stamped file with the new design, causing the
    // wrong card to be sent when admin triggers Send Access.
    $existingAccessFid = \Drupal::database()->select('webform_submission_data', 'w')
      ->fields('w', ['value'])
      ->condition('sid', $submission->id())
      ->condition('name', 'access_card_fid')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute()
      ->fetchField();

    $accessCardField = $config->get('access_card_field') ?: 'field_access_card';
    if (!$existingAccessFid && $node->hasField($accessCardField) && !$node->get($accessCardField)->isEmpty()) {
      $accessCardFile = $node->get($accessCardField)->entity;
      if ($accessCardFile) {
        [$nameLines, $nameOptions] = $this->accessNameArgs((int) $node->id(), $data, $config);
        [$qrPos, $qrMargin, $qrOffX, $qrOffY] = $this->accessQrArgs((int) $node->id(), $config);
        [$accessQrUri, $accessQrTmp] = $this->accessQrFile($qrFile->getFileUri(), $verifyUrl, (int) $node->id(), $config);
        try {
          $stampedAccessData = $this->stampAccessCard(
            $accessCardFile->getFileUri(),
            $accessQrUri,
            $qrPos,
            $qrMargin,
            $qrOffX,
            $qrOffY,
            $nameLines,
            $nameOptions
          );
        }
        finally {
          if ($accessQrTmp) @unlink($this->fileSystem->realpath($accessQrUri));
        }

        $accessDir  = 'public://invitation-access-cards';
        $this->fileSystem->prepareDirectory($accessDir, FileSystemInterface::CREATE_DIRECTORY);
        // Include timestamp in filename so re-stamps are never served from
        // browser or CDN cache — each re-stamp produces a unique file URL.
        $accessFilename = 'access-' . $token . '-' . time() . '.png';
        $stampedAccessFile = $this->fileRepository->writeData(
          $stampedAccessData,
          $accessDir . '/' . $accessFilename,
          FileSystemInterface::EXISTS_REPLACE
        );
        $stampedAccessFile->setPermanent();
        $stampedAccessFile->save();
        $this->saveSubmissionField($submission, 'access_card_fid', $stampedAccessFile->id());

        $this->logger->info('Access card stamped for submission @sid.', ['@sid' => $submission->id()]);
      }
    }
    elseif ($existingAccessFid) {
      $this->logger->info('Access card already stamped for submission @sid — skipping re-stamp.', ['@sid' => $submission->id()]);
    }
  }

  // ── Image stamping ────────────────────────────────────────────────────────

  public function stampInvitationCard(string $cardUri, string $guestName, $config): string {
    $cardPath = $this->fileSystem->realpath($cardUri);
    if (!$cardPath || !file_exists($cardPath)) {
      throw new \RuntimeException("Invitation card image not found: $cardUri");
    }
    $info = getimagesize($cardPath);
    if (!$info) throw new \RuntimeException("Cannot read image: $cardPath");

    if ($info[2] === IMAGETYPE_JPEG)      $cardImg = imagecreatefromjpeg($cardPath);
    elseif ($info[2] === IMAGETYPE_PNG)  $cardImg = imagecreatefrompng($cardPath);
    elseif ($info[2] === IMAGETYPE_WEBP) $cardImg = imagecreatefromwebp($cardPath);
    else throw new \RuntimeException("Unsupported image type: " . $info['mime']);

    $cardW = imagesx($cardImg);
    $cardH = imagesy($cardImg);
    imagealphablending($cardImg, TRUE);
    imagesavealpha($cardImg, TRUE);

    if ($config->get('name_enabled') && !empty($guestName)) {
      $this->overlayName($cardImg, $guestName, $cardW, $cardH, $config);
    }

    ob_start();
    imagepng($cardImg);
    $pngData = ob_get_clean();
    imagedestroy($cardImg);

    if (!$pngData) throw new \RuntimeException('imagepng() produced no output for invitation card.');
    return $pngData;
  }

  public function stampAccessCard(string $cardUri, string $qrUri, string $qrPosition, int $qrMargin, int $qrOffsetX = 0, int $qrOffsetY = 0, array $nameLines = [], array $nameOptions = []): string {
    $cardPath = $this->fileSystem->realpath($cardUri);
    $qrPath   = $this->fileSystem->realpath($qrUri);

    if (!$cardPath || !file_exists($cardPath)) {
      throw new \RuntimeException("Access card image not found: $cardUri");
    }
    $info = getimagesize($cardPath);
    if (!$info) throw new \RuntimeException("Cannot read access card image: $cardPath");

    if ($info[2] === IMAGETYPE_JPEG)      $cardImg = imagecreatefromjpeg($cardPath);
    elseif ($info[2] === IMAGETYPE_PNG)  $cardImg = imagecreatefrompng($cardPath);
    elseif ($info[2] === IMAGETYPE_WEBP) $cardImg = imagecreatefromwebp($cardPath);
    else throw new \RuntimeException("Unsupported image type: " . $info['mime']);

    $cardW = imagesx($cardImg);
    $cardH = imagesy($cardImg);
    imagealphablending($cardImg, TRUE);
    imagesavealpha($cardImg, TRUE);

    if ($qrPath && file_exists($qrPath)) {
      $qrImg = imagecreatefrompng($qrPath);
      if ($qrImg) {
        $qrW = imagesx($qrImg);
        $qrH = imagesy($qrImg);
        [$dx, $dy] = $this->calculatePosition($qrPosition, $cardW, $cardH, $qrW, $qrH, $qrMargin);
        // Fine-tune nudge on top of the anchor preset (positive X moves
        // right, positive Y moves down), independent of qrMargin — lets the
        // QR be nudged off dead-center (or off a corner) without having to
        // fight the anchor math itself. Clamp so the QR can never be pushed
        // fully off the card.
        $dx = max(0, min($cardW - $qrW, $dx + $qrOffsetX));
        $dy = max(0, min($cardH - $qrH, $dy + $qrOffsetY));
        imagecopy($cardImg, $qrImg, $dx, $dy, 0, 0, $qrW, $qrH);
        imagedestroy($qrImg);
      }
    }

    // Optional guest name (1–2 lines). Only passed when the event has
    // "Print name on access card" on — otherwise this is a no-op and the
    // access card is exactly the QR-only card it always was.
    if (!empty($nameLines)) {
      $this->overlayNameLines($cardImg, $nameLines, $cardW, $cardH, $nameOptions);
    }

    ob_start();
    imagepng($cardImg);
    $pngData = ob_get_clean();
    imagedestroy($cardImg);

    if (!$pngData) throw new \RuntimeException('imagepng() produced no output for access card.');
    return $pngData;
  }

  public function stampCardWithQrAndName(string $cardUri, string $qrUri, string $qrPosition, int $qrMargin, string $guestName, $config): string {
    return $this->stampInvitationCard($cardUri, $guestName, $config);
  }

  // ── Name overlay ──────────────────────────────────────────────────────────

  protected function overlayName($cardImg, string $name, int $cardW, int $cardH, $config): void {
    $r        = (int) ($config->get('name_color_r') ?? 255);
    $g        = (int) ($config->get('name_color_g') ?? 255);
    $b        = (int) ($config->get('name_color_b') ?? 255);
    $color    = imagecolorallocate($cardImg, $r, $g, $b);
    $fontSize = (int) ($config->get('name_font_size') ?? 36);
    $fontPath = $config->get('name_font_path') ?? '';
    $position = $config->get('name_position') ?? 'center';
    $offsetX  = (int) ($config->get('name_offset_x') ?? 0);
    $offsetY  = (int) ($config->get('name_offset_y') ?? 0);

    if ($fontPath && file_exists($fontPath)) {
      $bbox  = imagettfbbox($fontSize, 0, $fontPath, $name);
      $textW = abs($bbox[4] - $bbox[0]);
      $textH = abs($bbox[5] - $bbox[1]);
      [$bx, $by] = $this->namePosition($position, $cardW, $cardH, $textW, $textH);
      $bx += $offsetX;
      $by += $offsetY;
      $shadow = imagecolorallocatealpha($cardImg, 0, 0, 0, 80);
      imagettftext($cardImg, $fontSize, 0, $bx + 2, $by + 2, $shadow, $fontPath, $name);
      imagettftext($cardImg, $fontSize, 0, $bx, $by, $color, $fontPath, $name);
    }
    else {
      $gdFont = 5;
      $textW  = strlen($name) * imagefontwidth($gdFont);
      $textH  = imagefontheight($gdFont);
      [$bx, $by] = $this->namePosition($position, $cardW, $cardH, $textW, $textH);
      $bx += $offsetX;
      $by += $offsetY;
      imagestring($cardImg, $gdFont, $bx, $by, $name, $color);
    }
  }

  protected function namePosition(string $pos, int $cW, int $cH, int $tW, int $tH): array {
    if ($pos === 'top-left')      return [40, $tH + 40];
    if ($pos === 'top-center')    return [($cW - $tW) / 2, $tH + 40];
    if ($pos === 'top-right')     return [$cW - $tW - 40, $tH + 40];
    if ($pos === 'middle-left')   return [40, $cH / 2];
    if ($pos === 'middle-right')  return [$cW - $tW - 40, $cH / 2];
    if ($pos === 'bottom-left')   return [40, $cH - 60];
    if ($pos === 'bottom-right')  return [$cW - $tW - 40, $cH - 60];
    if ($pos === 'bottom-center') return [($cW - $tW) / 2, $cH - 60];
    return [($cW - $tW) / 2, $cH / 2];
  }

  // ── Access card name (two lines) ──────────────────────────────────────────

  /**
   * Draws one or two lines of text (e.g. a guest's name) onto a card image.
   *
   * Used only by stampAccessCard() when the event has "Print name on access
   * card" switched on — the invitation-card overlayName() above is untouched.
   *
   * Line 1 uses font_size / font_path_resolved / color. Line 2 can have its
   * own font (e.g. regular under a bold line 1), a size as a % of line 1,
   * and its own colour. If the widest line is wider than max_width_pct of
   * the card, both lines are scaled down together (line 1 never below
   * min_font_size) so long names stay inside the design.
   *
   * @param resource|\GdImage $cardImg
   * @param string[] $lines   1 or 2 non-empty lines.
   * @param array    $opts    Per-event settings (see eventSettingsDefaults())
   *                          plus 'font_path_resolved' and
   *                          'line2_font_path_resolved'.
   */
  protected function overlayNameLines($cardImg, array $lines, int $cardW, int $cardH, array $opts): void {
    $lines = array_values(array_filter(array_map('trim', $lines), 'strlen'));
    if (empty($lines)) {
      return;
    }
    $lines = array_slice($lines, 0, 2);

    $position = (string) ($opts['position'] ?? 'center');
    $offsetX  = (int) ($opts['offset_x'] ?? 0);
    $offsetY  = (int) ($opts['offset_y'] ?? 0);
    $margin   = 40;

    [$r, $g, $b] = self::hexToRgb((string) ($opts['color'] ?? '#000000'));
    $color1 = imagecolorallocate($cardImg, $r, $g, $b);
    $c2hex  = trim((string) ($opts['line2_color'] ?? ''));
    if ($c2hex !== '') {
      [$r, $g, $b] = self::hexToRgb($c2hex);
    }
    $color2 = imagecolorallocate($cardImg, $r, $g, $b);

    $font1 = (string) ($opts['font_path_resolved'] ?? '');
    $font2 = (string) ($opts['line2_font_path_resolved'] ?? '') ?: $font1;

    // No usable TrueType font — fall back to GD's built-in font so the card
    // is still produced (tiny text, but never a failed stamp).
    if (!$font1 || !is_file($font1) || !is_file($font2)) {
      $this->logger->warning('Access card name: no TTF font found — using GD built-in font. Set a font in Event Card Settings.');
      $gdFont = 5;
      $lineH  = imagefontheight($gdFont) + 4;
      $top    = $this->nameBlockTop($position, $cardH, $lineH * count($lines), $margin) + $offsetY;
      foreach ($lines as $i => $line) {
        $w = strlen($line) * imagefontwidth($gdFont);
        $x = $this->nameLineX($position, $cardW, $w, $margin) + $offsetX;
        imagestring($cardImg, $gdFont, (int) $x, (int) ($top + $i * $lineH), $line, $i ? $color2 : $color1);
      }
      return;
    }

    $size1    = max(6.0, (float) ($opts['font_size'] ?? 48));
    $minSize  = max(6.0, min($size1, (float) ($opts['min_font_size'] ?? 20)));
    $ratio2   = max(0.2, min(2.0, ((float) ($opts['line2_size_pct'] ?? 100)) / 100));
    $maxW     = $cardW * max(10, min(100, (int) ($opts['max_width_pct'] ?? 80))) / 100;
    $spacing  = max(0.8, min(3.0, (float) ($opts['line_spacing'] ?? 1.25)));
    $fonts    = [$font1, $font2];

    // Per-line size for a given line-1 size.
    $sizesFor = fn(float $s1) => [$s1, max(6.0, round($s1 * $ratio2, 1))];
    $widest = function (float $s1) use ($lines, $fonts, $sizesFor): int {
      $sizes = $sizesFor($s1);
      $max = 0;
      foreach ($lines as $i => $line) {
        $bb  = imagettfbbox($sizes[$i], 0, $fonts[$i], $line);
        $max = max($max, $bb[2] - $bb[0]);
      }
      return $max;
    };

    // Scale both lines down together until the widest one fits.
    while ($size1 > $minSize && $widest($size1) > $maxW) {
      $size1 = max($minSize, $size1 - 1);
    }
    if ($widest($size1) > $maxW) {
      $this->logger->notice('Access card name "@n" is wider than the allowed area even at the minimum font size.', ['@n' => implode(' / ', $lines)]);
    }
    $sizes = $sizesFor($size1);

    // Fixed per-line metrics ("Ag") so lines sit on an even rhythm whether
    // or not they contain ascenders/descenders.
    $asc = $desc = [];
    foreach ($lines as $i => $line) {
      $m        = imagettfbbox($sizes[$i], 0, $fonts[$i], 'Ag');
      $asc[$i]  = abs($m[7]);
      $desc[$i] = abs($m[1]);
    }
    // Baseline-to-baseline gap between line 1 and line 2.
    $gap    = count($lines) > 1 ? (int) round(($desc[0] + $asc[1]) * $spacing) : 0;
    $blockH = $asc[0] + $gap + $desc[count($lines) - 1];
    $top    = $this->nameBlockTop($position, $cardH, $blockH, $margin) + $offsetY;

    $shadow   = !empty($opts['shadow']) ? imagecolorallocatealpha($cardImg, 0, 0, 0, 80) : NULL;
    $baseline = $top + $asc[0];

    foreach ($lines as $i => $line) {
      if ($i > 0) {
        $baseline += $gap;
      }
      $bbox = imagettfbbox($sizes[$i], 0, $fonts[$i], $line);
      $x    = $this->nameLineX($position, $cardW, $bbox[2] - $bbox[0], $margin) + $offsetX - $bbox[0];
      if ($shadow !== NULL) {
        imagettftext($cardImg, $sizes[$i], 0, (int) $x + 2, (int) $baseline + 2, $shadow, $fonts[$i], $line);
      }
      imagettftext($cardImg, $sizes[$i], 0, (int) $x, (int) $baseline, $i ? $color2 : $color1, $fonts[$i], $line);
    }
  }

  /** Top Y of the text block for the chosen anchor (same presets as namePosition()). */
  protected function nameBlockTop(string $pos, int $cH, int $blockH, int $margin): int {
    if (str_starts_with($pos, 'top'))    return $margin;
    if (str_starts_with($pos, 'bottom')) return $cH - $margin - $blockH;
    return (int) round(($cH - $blockH) / 2);
  }

  /** Left X of one line: lines are left-, right- or centre-aligned to match the anchor. */
  protected function nameLineX(string $pos, int $cW, int $lineW, int $margin): int {
    if (str_ends_with($pos, 'left'))  return $margin;
    if (str_ends_with($pos, 'right')) return $cW - $margin - $lineW;
    return (int) round(($cW - $lineW) / 2);
  }

  public static function hexToRgb(string $hex): array {
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) {
      $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
      return [0, 0, 0];
    }
    return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
  }

  // ── Guest name, content types, per-node webforms, event date/venue ───────

  /**
   * The guest's name from submission data. Event webforms use the key
   * `custom_name`; the invitation webform uses `name` — read whichever is
   * filled, so every webform works without configuration. Composite
   * (first/last…) values are joined with spaces.
   */
  public static function guestName(array $data): string {
    foreach (['custom_name', 'name'] as $key) {
      if (!isset($data[$key])) continue;
      $v = $data[$key];
      if (is_array($v)) {
        $v = implode(' ', array_filter(array_map(fn($p) => is_scalar($p) ? (string) $p : '', $v), 'strlen'));
      }
      $v = trim(preg_replace('/\s+/u', ' ', (string) $v));
      if ($v !== '') return $v;
    }
    return '';
  }

  /**
   * Content types the module manages: the configured invitation type plus
   * the extra types (default "event").
   *
   * @return string[]
   */
  public function managedNodeTypes(): array {
    $config = $this->configFactory->get('invitation_qr.settings');
    $types  = [$config->get('node_type') ?: 'invitation'];
    $extra  = $config->get('extra_node_types');
    $extra  = $extra === NULL ? 'event' : (string) $extra;
    foreach (preg_split('/[\s,]+/', $extra, -1, PREG_SPLIT_NO_EMPTY) as $t) {
      $types[] = $t;
    }
    return array_values(array_unique($types));
  }

  /** TRUE for the configured invitation type, FALSE for event-style types. */
  public function isInvitationType(object $node): bool {
    $config = $this->configFactory->get('invitation_qr.settings');
    return $node->bundle() === ($config->get('node_type') ?: 'invitation');
  }

  /**
   * The webform holding this node's guests.
   *
   * Invitation nodes: the module's configured webform (unchanged).
   * Event nodes: their own registration webform — the field_webform1
   * reference first, then the plain-text field_webform_id mirror (same
   * lookup as the event_registration module), else the configured one.
   */
  public function webformIdForNode(object $node): string {
    $default = (string) ($this->configFactory->get('invitation_qr.settings')->get('webform_id') ?: 'invitation_webform');
    if ($this->isInvitationType($node)) {
      return $default;
    }
    if ($node->hasField('field_webform1') && !$node->get('field_webform1')->isEmpty()) {
      $item = $node->get('field_webform1')->first();
      $id   = (string) ($item->target_id ?? '');
      if ($id !== '') return $id;
    }
    if ($node->hasField('field_webform_id') && !$node->get('field_webform_id')->isEmpty()) {
      $id = trim((string) $node->get('field_webform_id')->value);
      if ($id !== '') return $id;
    }
    return $default;
  }

  /**
   * Whether the module should process this submission: either it's on the
   * configured invitation webform, or it belongs to a managed event node
   * whose own webform is this submission's webform.
   */
  public function isManagedSubmission(WebformSubmissionInterface $submission): bool {
    $wid = $submission->getWebform()->id();
    if ($wid === $this->configFactory->get('invitation_qr.settings')->get('webform_id')) {
      return TRUE;
    }
    if (isset($this->webformEventMap()[$wid])) {
      return TRUE;
    }
    $source = $submission->getSourceEntity();
    return $source
      && $source->getEntityTypeId() === 'node'
      && in_array($source->bundle(), $this->managedNodeTypes(), TRUE)
      && $this->webformIdForNode($source) === $wid;
  }

  /**
   * Event date for display. field_event_date is the (end) date; when
   * field_event_start is also set and different, show "start – end".
   */
  public function eventDateDisplay(object $node): string {
    $end   = $this->formatEventDate($this->getNodeFieldValue($node, 'field_event_date'));
    $start = $this->formatEventDate($this->getNodeFieldValue($node, 'field_event_start'));
    if ($start !== '' && $end !== '' && $start !== $end) {
      return $start . ' – ' . $end;
    }
    return $end !== '' ? $end : $start;
  }

  /** Venue for display: field_event_venue, else field_event_address. */
  public function eventVenueDisplay(object $node): string {
    $venue = $this->getNodeFieldValue($node, 'field_event_venue');
    return $venue !== '' ? $venue : $this->getNodeFieldValue($node, 'field_event_address');
  }

  // ── Participation (physical/virtual) and extra registration webforms ─────

  /**
   * Only physical participants get QR codes / access cards.
   *
   * Uses the webform element `participation_type` (options `physical` /
   * `virtual`). Webforms without that element, and registrants who left
   * it blank (e.g. manual uploads), are treated as physical.
   */
  public static function isPhysicalParticipant(array $data): bool {
    $v = $data['participation_type'] ?? '';
    if (is_array($v)) {
      $v = (string) reset($v);
    }
    $v = strtolower(trim((string) $v));
    return $v === '' || $v === 'physical';
  }

  const WEBFORM_EVENT_MAP = 'invitation_qr.webform_event_map';

  /**
   * Extra webforms attached to events in Event Card Settings, as
   * [webform_id => nid]. All submissions of such a webform belong to that
   * event, whether or not they were submitted "on" the event node (e.g.
   * manual-upload webforms).
   */
  public function webformEventMap(): array {
    $map = \Drupal::state()->get(self::WEBFORM_EVENT_MAP, []);
    return is_array($map) ? $map : [];
  }

  /** Re-points this node's extra webforms in the map. */
  public function setExtraWebformsForNode(int $nid, array $webformIds): void {
    $map = array_filter($this->webformEventMap(), fn($n) => (int) $n !== $nid);
    foreach ($webformIds as $wid) {
      $map[(string) $wid] = $nid;
    }
    \Drupal::state()->set(self::WEBFORM_EVENT_MAP, $map);
  }

  /** Extra webform ids for a node (never including its primary webform). */
  public function extraWebformsForNode(object $node): array {
    $extra = (array) ($this->getEventSettings((int) $node->id())['extra_webforms'] ?? []);
    $primary = $this->webformIdForNode($node);
    return array_values(array_diff(array_filter(array_map('strval', $extra), 'strlen'), [$primary]));
  }

  // ── Per-event settings (download-only mode + access-card name) ────────────
  //
  // Stored in State, one entry per Invitation node, so no node fields or
  // schema changes are needed. An event with no saved settings gets the
  // defaults below — i.e. the original WhatsApp workflow, no name on the
  // access card — so existing events behave exactly as before.

  const EVENT_SETTINGS_PREFIX = 'invitation_qr.event_settings.';

  public static function eventSettingsDefaults(): array {
    return [
      // TRUE = never send anything to Twilio for this event; cards are only
      // stamped and downloaded (single or ZIP).
      'download_only'       => FALSE,
      // Print the guest's name on the access card under/around the QR.
      'access_name_enabled' => FALSE,
      // 'split'  = take one webform field and break it over two lines
      //            (at a "|" if the editor typed one, else the space nearest
      //            the middle).
      // 'fields' = line 1 and line 2 each come from their own webform field.
      'name_source'         => 'split',
      // How 'split' breaks one name: 'surname' = last word on line 2
      // ("Dr Dasfwang" / "Data"); 'balanced' = space nearest the middle.
      // A "|" typed in the name always wins.
      'split_mode'          => 'surname',
      // '' = the guest name (custom_name, else name).
      'line1_field'         => '',
      'line2_field'         => '',
      'uppercase'           => FALSE,
      // Line 1 (bold by default).
      'font_path'           => '',
      'font_size'           => 72,
      'min_font_size'       => 28,
      'color'               => '#000000',
      // Line 2 (regular by default), sized as a % of line 1. Blank colour =
      // same as line 1.
      'line2_font_path'     => '',
      'line2_size_pct'      => 70,
      'line2_color'         => '',
      'line_spacing'        => 1.1,
      'max_width_pct'       => 85,
      'shadow'              => FALSE,
      'position'            => 'center',
      'offset_x'            => 0,
      'offset_y'            => 0,
      // Optional per-event QR placement for the access card. Off = use the
      // global QR settings, exactly as before.
      'qr_override'         => FALSE,
      'qr_position'         => 'bottom-right',
      'qr_size'             => 150,
      'qr_margin'           => 20,
      'qr_offset_x'         => 0,
      'qr_offset_y'         => 0,
      // Extra registration webforms whose submissions all belong to this
      // event (e.g. physical manual-upload forms). The event's own
      // webform (field_webform1 / field_webform_id) is always included.
      'extra_webforms'      => [],
    ];
  }

  public function getEventSettings(int $nid): array {
    $defaults = self::eventSettingsDefaults();
    // Event-type nodes (conference registrations) default to download-only
    // so registrants are never auto-messaged on WhatsApp unless an admin
    // explicitly unticks it. Invitation nodes keep the WhatsApp default.
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if ($node && !$this->isInvitationType($node)) {
      $defaults['download_only'] = TRUE;
    }
    $saved = \Drupal::state()->get(self::EVENT_SETTINGS_PREFIX . $nid, []);
    return array_merge($defaults, is_array($saved) ? $saved : []);
  }

  public function saveEventSettings(int $nid, array $settings): void {
    $clean = array_intersect_key($settings, self::eventSettingsDefaults());
    \Drupal::state()->set(self::EVENT_SETTINGS_PREFIX . $nid, $clean);
  }

  public function isDownloadOnly(?int $nid): bool {
    return $nid ? !empty($this->getEventSettings($nid)['download_only']) : FALSE;
  }

  /** Download-only check for a guest, via their parent Invitation node. */
  public function isDownloadOnlySubmission(int $sid): bool {
    $sub = $this->entityTypeManager->getStorage('webform_submission')->load($sid);
    if (!$sub) {
      return FALSE;
    }
    $node = $this->findParentNode($sub);
    return $node ? $this->isDownloadOnly((int) $node->id()) : FALSE;
  }

  /**
   * Builds the 1–2 name lines for a guest's access card.
   *
   * @return string[]
   */
  public function buildAccessNameLines(array $data, array $settings): array {
    $val = function (string $key) use ($data): string {
      if ($key === '' || !isset($data[$key])) return '';
      $v = $data[$key];
      if (is_array($v)) {
        // Composite name elements (title/first/last…) — join the parts.
        $v = implode(' ', array_filter(array_map('strval', $v), 'strlen'));
      }
      return trim(preg_replace('/\s+/u', ' ', (string) $v));
    };

    if (($settings['name_source'] ?? 'split') === 'fields') {
      $f1    = (string) ($settings['line1_field'] ?? '');
      $lines = [
        in_array($f1, ['', 'name', 'custom_name'], TRUE) ? self::guestName($data) : $val($f1),
        $val((string) $settings['line2_field']),
      ];
    }
    else {
      $field = (string) ($settings['line1_field'] ?? '');
      $lines = self::splitNameIntoTwoLines(
        in_array($field, ['', 'name', 'custom_name'], TRUE) ? self::guestName($data) : $val($field),
        (string) ($settings['split_mode'] ?? 'surname')
      );
    }

    $lines = array_values(array_filter($lines, 'strlen'));
    if (!empty($settings['uppercase'])) {
      $lines = array_map(fn($l) => mb_strtoupper($l, 'UTF-8'), $lines);
    }
    return $lines;
  }

  /**
   * Splits one name into at most two lines.
   *
   * "Mr Tunde Bakare | Mrs Funmi Bakare" → split at the "|" (editor's choice).
   * mode 'surname':  "Dr Dasfwang Data"  → ["Dr Dasfwang", "Data"].
   * mode 'balanced': "Chief Mrs Adebayo-Okonkwo" → space nearest the middle.
   * A single word stays on one line.
   */
  public static function splitNameIntoTwoLines(string $name, string $mode = 'balanced'): array {
    $name = trim($name);
    if ($name === '') return [];

    foreach (["\n", '|'] as $sep) {
      if (str_contains($name, $sep)) {
        [$a, $b] = array_map('trim', explode($sep, $name, 2));
        return array_values(array_filter([$a, $b], 'strlen'));
      }
    }

    $words = preg_split('/\s+/u', $name);
    if (count($words) < 2) return [$name];

    if ($mode === 'surname') {
      $last = array_pop($words);
      return [implode(' ', $words), $last];
    }

    $total = mb_strlen($name);
    $best  = 1;
    $bestDiff = PHP_INT_MAX;
    for ($i = 1; $i < count($words); $i++) {
      $left = mb_strlen(implode(' ', array_slice($words, 0, $i)));
      $diff = abs($left - ($total - $left - 1));
      if ($diff < $bestDiff) {
        $bestDiff = $diff;
        $best = $i;
      }
    }
    return [implode(' ', array_slice($words, 0, $best)), implode(' ', array_slice($words, $best))];
  }

  /**
   * Font for access-card name line 1: event font → bundled Source Sans 3
   * Bold. (The global invitation name font is deliberately NOT used here,
   * so access cards look the same on every server.)
   */
  public function resolveAccessFontPath(array $settings, $config): string {
    return $this->firstExistingFont([(string) ($settings['font_path'] ?? ''), $this->bundledFont('SourceSans3-Bold.ttf')]);
  }

  /** Font for line 2: event line-2 font → bundled Source Sans 3 Regular. */
  public function resolveAccessLine2FontPath(array $settings): string {
    return $this->firstExistingFont([(string) ($settings['line2_font_path'] ?? ''), $this->bundledFont('SourceSans3-Regular.ttf')]);
  }

  protected function bundledFont(string $file): string {
    return DRUPAL_ROOT . '/' . \Drupal::service('extension.list.module')->getPath('invitation_qr') . '/fonts/' . $file;
  }

  protected function firstExistingFont(array $candidates): string {
    foreach ($candidates as $path) {
      if ($path !== '' && is_file($path)) return $path;
    }
    return '';
  }

  /**
   * QR placement for an event's access cards:
   * [position, margin, offsetX, offsetY, size]. Uses the global settings
   * unless the event has "Override QR placement" on.
   */
  public function accessQrArgs(int $nid, $config): array {
    $s = $this->getEventSettings($nid);
    if (!empty($s['qr_override'])) {
      return [(string) $s['qr_position'], (int) $s['qr_margin'], (int) $s['qr_offset_x'], (int) $s['qr_offset_y'], max(50, (int) $s['qr_size'])];
    }
    return [
      $config->get('qr_position') ?: 'bottom-right',
      (int) ($config->get('qr_margin') ?: 20),
      (int) ($config->get('qr_offset_x') ?? 0),
      (int) ($config->get('qr_offset_y') ?? 0),
      (int) ($config->get('qr_size') ?: 150),
    ];
  }

  /**
   * QR file to stamp on the access card. Normally the guest's saved QR; when
   * the event overrides the QR size, a same-content QR at that size is
   * written to temporary:// (caller deletes it). Returns [uri, isTemporary].
   */
  public function accessQrFile(string $savedQrUri, string $content, int $nid, $config): array {
    $s = $this->getEventSettings($nid);
    $globalSize = (int) ($config->get('qr_size') ?: 150);
    if (empty($s['qr_override']) || (int) $s['qr_size'] === $globalSize) {
      return [$savedQrUri, FALSE];
    }
    $uri = 'temporary://iqr-' . $nid . '-' . bin2hex(random_bytes(6)) . '.png';
    file_put_contents($uri, $this->generateQrPng($content, max(50, (int) $s['qr_size'])));
    return [$uri, TRUE];
  }

  /**
   * Name lines + drawing options for an access card, or [[], []] when the
   * event doesn't print names on access cards.
   */
  public function accessNameArgs(int $nid, array $data, $config): array {
    $settings = $this->getEventSettings($nid);
    if (empty($settings['access_name_enabled'])) {
      return [[], []];
    }
    $settings['font_path_resolved']       = $this->resolveAccessFontPath($settings, $config);
    $settings['line2_font_path_resolved'] = $this->resolveAccessLine2FontPath($settings);
    return [$this->buildAccessNameLines($data, $settings), $settings];
  }

  // ── Date formatter ────────────────────────────────────────────────────────

  public function formatEventDate(string $value): string {
    if (empty($value)) return '';
    $ts = is_numeric($value) ? (int) $value : strtotime($value);
    if ($ts && $ts > 0) {
      return date('d-m-Y', $ts);
    }
    return $value;
  }

  // ── Field value helpers ────────────────────────────────────────────────────

  public function getNodeFieldValue(object $node, string $fieldName): string {
    if (!$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
      return '';
    }
    $item = $node->get($fieldName)->first();
    if (!$item) return '';
    $val = $item->uri ?? $item->value ?? null;
    if ($val === null) $val = $item->getString();
    return trim((string) $val);
  }

  public function resolveToken(string $token, string $guestName, object $node, array $submissionData = []): string {
    if ($token === 'guest_name')        return $guestName;
    if ($token === 'bride_father_name') return $this->getNodeFieldValue($node, 'field_bride_father_name');
    if ($token === 'groom_father_name') return $this->getNodeFieldValue($node, 'field_groom_father_name');
    if ($token === 'bride_name')        return $this->getNodeFieldValue($node, 'field_bride_name');
    if ($token === 'groom_name')        return $this->getNodeFieldValue($node, 'field_groom_name');
    if ($token === 'event_date')        return $this->eventDateDisplay($node);
    if ($token === 'event_venue')       return $this->eventVenueDisplay($node);
    if ($token === 'event_time')        return $this->getNodeFieldValue($node, 'field_event_time');
    if ($token === 'event_title')       return $node->label();
    if ($token === 'zoom_link')         return $this->getNodeFieldValue($node, 'field_zoom_link');

    // Stamped card URLs — loaded directly from DB because getData() does not
    // return fields saved via direct DB insert (saveSubmissionField).
    //
    // IMPORTANT: Twilio Media URL field is set to "https://iventmaster.com/{{9}}"
    // so we must return only the PATH portion (without domain) so Twilio
    // constructs the correct full URL: https://iventmaster.com/PATH.
    if ($token === 'stamped_invitation_card_url') {
      $fid = $submissionData['stamped_card_fid'] ?? NULL;
      if (!$fid && !empty($submissionData['sid'])) {
        $fid = \Drupal::database()->select('webform_submission_data', 'w')
          ->fields('w', ['value'])
          ->condition('sid', $submissionData['sid'])
          ->condition('name', 'stamped_card_fid')
          ->condition('property', '')
          ->condition('delta', 0)
          ->execute()
          ->fetchField();
      }
      if ($fid) {
        $file = \Drupal::entityTypeManager()->getStorage('file')->load((int) $fid);
        if ($file) {
          $fullUrl  = $this->getAbsoluteFileUrl($file->getFileUri());
          $baseUrl  = \Drupal::request()->getSchemeAndHttpHost();
          // Strip domain — return path only so Twilio appends to its base URL.
          $path = ltrim(str_replace($baseUrl, '', $fullUrl), '/');
          $this->logger->info('stamped_invitation_card_url resolved path: @path (full: @url)', [
            '@path' => $path,
            '@url'  => $fullUrl,
          ]);
          return $path;
        }
      }
      $this->logger->warning('stamped_invitation_card_url: no fid found. submissionData keys: @data', [
        '@data' => json_encode(array_keys($submissionData)),
      ]);
      return '';
    }

    // Bare QR code image — independent of either card. Used as the fallback
    // media when a node has no access_card image to stamp the QR onto (or
    // by any template that just wants the raw QR directly).
    if ($token === 'qr_code_url') {
      $fid = $submissionData['qr_fid'] ?? NULL;
      if (!$fid && !empty($submissionData['sid'])) {
        $fid = \Drupal::database()->select('webform_submission_data', 'w')
          ->fields('w', ['value'])
          ->condition('sid', $submissionData['sid'])
          ->condition('name', 'qr_fid')
          ->condition('property', '')
          ->condition('delta', 0)
          ->execute()
          ->fetchField();
      }
      if ($fid) {
        $file = \Drupal::entityTypeManager()->getStorage('file')->load((int) $fid);
        if ($file) {
          $fullUrl = $this->getAbsoluteFileUrl($file->getFileUri());
          $baseUrl = \Drupal::request()->getSchemeAndHttpHost();
          $path    = ltrim(str_replace($baseUrl, '', $fullUrl), '/');
          return $path;
        }
      }
      $this->logger->warning('qr_code_url: no fid found. submissionData keys: @data', [
        '@data' => json_encode(array_keys($submissionData)),
      ]);
      return '';
    }

    if ($token === 'stamped_access_card_url') {
      $fid = $submissionData['access_card_fid'] ?? NULL;
      if (!$fid && !empty($submissionData['sid'])) {
        $fid = \Drupal::database()->select('webform_submission_data', 'w')
          ->fields('w', ['value'])
          ->condition('sid', $submissionData['sid'])
          ->condition('name', 'access_card_fid')
          ->condition('property', '')
          ->condition('delta', 0)
          ->execute()
          ->fetchField();
      }
      if ($fid) {
        $file = \Drupal::entityTypeManager()->getStorage('file')->load((int) $fid);
        if ($file) {
          $fullUrl  = $this->getAbsoluteFileUrl($file->getFileUri());
          $baseUrl  = \Drupal::request()->getSchemeAndHttpHost();
          $path = ltrim(str_replace($baseUrl, '', $fullUrl), '/');
          $this->logger->info('stamped_access_card_url resolved path: @path (full: @url)', [
            '@path' => $path,
            '@url'  => $fullUrl,
          ]);
          return $path;
        }
      }
      $this->logger->warning('stamped_access_card_url: no fid found. submissionData keys: @data', [
        '@data' => json_encode(array_keys($submissionData)),
      ]);
      return '';
    }

    return '';
  }

  /**
   * Builds ContentVariables JSON for a Twilio template.
   * All values must be non-empty strings — Twilio rejects null/''.
   */
  public function buildContentVariables(array $templateVariables, string $guestName, object $node, array $submissionData = []): string {
    $vars = [];
    foreach ($templateVariables as $num => $token) {
      $resolved = $this->resolveToken($token, $guestName, $node, $submissionData);
      $resolved = preg_replace('/[\r\n\t]/', ' ', $resolved);
      $resolved = preg_replace('/\s{5,}/', '    ', $resolved);
      $resolved = trim($resolved);
      if ($resolved === '') {
        $resolved = '-';
      }
      $vars[(string) $num] = $resolved;
    }
    $json = json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $this->logger->info('ContentVariables built: @json', ['@json' => $json]);
    return $json;
  }

  // ── Global blocklist ───────────────────────────────────────────────────────
  //
  // Numbers that had a genuine delivery failure (bad number, blocked us,
  // opted out, invalid WhatsApp account, etc.) are recorded here and skipped
  // on every future send — single, bulk, adhoc, RSVP reminder, all of it,
  // since every send path funnels through sendViaContentSid(), sendViaTwilio()
  // or sendCardImage() below, and all three check isBlocklisted() first.
  //
  // Numbers that failed ONLY because we hit our own platform sending-rate
  // limit (Twilio/WhatsApp error 63018) are deliberately NOT added — that is
  // a "try again later" problem, not a problem with the number.

  const BLOCKLIST_KV_COLLECTION = 'invitation_qr_blocklist';

  /**
   * Normalises a phone number to the same +digits key used everywhere else.
   */
  protected function blocklistKey(string $phone): string {
    $key = preg_replace('/[^0-9+]/', '', $phone);
    if ($key !== '' && !str_starts_with($key, '+')) {
      $key = '+' . $key;
    }
    return $key;
  }

  /**
   * Twilio/WhatsApp error codes that mean "our own sending rate was exceeded"
   * rather than "something is wrong with this number". These must NEVER
   * result in a blocklist entry.
   *
   * IMPORTANT: only 63018 actually belongs here. Per Twilio's own error
   * reference:
   *  - 63018 = sender throughput exceeded (default cap ~80 msg/sec) — a real,
   *    transient rate issue, safe to treat as "pause and retry".
   *  - 63032 = "We cannot send this message to this user because of a
   *    WhatsApp limitation" — a PER-RECIPIENT restriction (that specific
   *    number is in a WhatsApp experiment blocking delivery to them).
   *  - 63033 = "Recipient opted out to receive message" — a PER-RECIPIENT
   *    consent issue (that guest opted out of marketing messages).
   * 63032 and 63033 have nothing to do with sending rate. Previously
   * lumping them in here meant a single unlucky recipient hitting either
   * of them would get misread as "the whole campaign just hit its daily
   * quota", recording that moment's count as a bogus ceiling that then
   * blocked every other guest for up to 30 days. They now fall through to
   * the normal per-number blocklist path instead (same as any other
   * genuine delivery failure) — skip that one guest, keep sending to
   * everyone else.
   */
  public static function isRateLimitErrorCode(string $errorCode): bool {
    return in_array((string) $errorCode, ['63018'], TRUE);
  }

  /**
   * Twilio/WhatsApp error codes that mean "Meta/WhatsApp blocked this
   * message at the template/policy level" rather than "this phone number is
   * bad". These must NEVER result in a blocklist entry, but — unlike
   * isRateLimitErrorCode() above — they also must NOT be treated as a
   * sending-rate signal (do not call recordObservedRateLimit() for these).
   *
   * - 63049 = "Meta blocks delivery of a WhatsApp message that uses a
   *   Marketing template." Per Twilio's error reference, this is a
   *   template-category policy block: permanent for U.S. recipients since
   *   April 1, 2025 (Meta no longer delivers Marketing-category templates to
   *   US numbers at all), and can be a temporary Meta-side throttle for
   *   non-U.S. recipients. Either way it says nothing about whether this
   *   specific phone number is valid or reachable — blocklisting the number
   *   would incorrectly skip them on every future send (including sends
   *   using a non-Marketing template), and folding it into the rate-limit
   *   bucket would incorrectly poison the daily-conversation-limit ceiling
   *   for every other recipient. So it gets its own category: skip
   *   blocklisting, skip the rate-limit ceiling, just log it and move on.
   */
  public static function isPolicyBlockErrorCode(string $errorCode): bool {
    return in_array((string) $errorCode, ['63049'], TRUE);
  }

  public function isBlocklisted(string $phone): bool {
    $key = $this->blocklistKey($phone);
    if ($key === '') {
      return FALSE;
    }
    return \Drupal::keyValue(self::BLOCKLIST_KV_COLLECTION)->has($key);
  }

  /**
   * Adds a number to the global blocklist. Safe to call repeatedly — updates
   * the existing entry (last-seen time, latest error) instead of duplicating.
   */
  public function addToBlocklist(string $phone, string $reason, string $errorCode = '', string $messageStatus = ''): void {
    $key = $this->blocklistKey($phone);
    if ($key === '') {
      return;
    }

    $kv       = \Drupal::keyValue(self::BLOCKLIST_KV_COLLECTION);
    $existing = $kv->get($key, []);
    $now      = \Drupal::time()->getCurrentTime();

    $kv->set($key, [
      'phone'        => $key,
      'reason'       => $reason,
      'error_code'   => $errorCode,
      'status'       => $messageStatus,
      'first_seen'   => $existing['first_seen'] ?? $now,
      'last_seen'    => $now,
      'fail_count'   => (int) ($existing['fail_count'] ?? 0) + 1,
    ]);

    $this->logger->warning('Added @phone to global blocklist (reason=@reason errorCode=@code status=@status).', [
      '@phone'  => $key,
      '@reason' => $reason,
      '@code'   => $errorCode,
      '@status' => $messageStatus,
    ]);
  }

  public function removeFromBlocklist(string $phone): void {
    $key = $this->blocklistKey($phone);
    if ($key === '') {
      return;
    }
    \Drupal::keyValue(self::BLOCKLIST_KV_COLLECTION)->delete($key);
    $this->logger->info('Removed @phone from global blocklist.', ['@phone' => $key]);
  }

  /**
   * Returns all blocklist entries, newest failure first.
   */
  public function getBlocklist(): array {
    $all = \Drupal::keyValue(self::BLOCKLIST_KV_COLLECTION)->getAll();
    uasort($all, fn($a, $b) => ($b['last_seen'] ?? 0) <=> ($a['last_seen'] ?? 0));
    return $all;
  }

  // ── Daily sending-rate throttle ──────────────────────────────────────────────
  //
  // WhatsApp caps how many NEW unique conversations a business-initiated
  // template message can open in a rolling 24h window (Tier 1 = 250, Tier 2 =
  // 1,000, Tier 3 = 10,000 — configurable in settings to match your actual
  // approved tier). Every number we successfully open a template conversation
  // with (sendViaContentSid) is recorded here with a timestamp. Before each
  // send, processSendQueueItem() checks whether we're still under the cap for
  // this rolling window — if not, the whole batch run stops itself instead of
  // marking guests as "failed" (which used to require a manual Resend click
  // for every one of them, exactly the busywork this replaces).

  const RATE_WINDOW_KV_COLLECTION = 'invitation_qr_rate_window';
  const RATE_WINDOW_SECONDS       = 86400;

  /**
   * Records that we opened (or re-used) a conversation with this number.
   */
  public function recordConversationOpened(string $phone): void {
    $key = $this->blocklistKey($phone);
    if ($key === '') {
      return;
    }
    \Drupal::keyValue(self::RATE_WINDOW_KV_COLLECTION)->set($key, \Drupal::time()->getCurrentTime());
  }

  /**
   * Counts unique numbers messaged within the current rolling window, and
   * opportunistically prunes entries that have aged out so the store doesn't
   * grow forever.
   */
  protected function getRolling24hConversationCount(): int {
    $kv     = \Drupal::keyValue(self::RATE_WINDOW_KV_COLLECTION);
    $cutoff = \Drupal::time()->getCurrentTime() - self::RATE_WINDOW_SECONDS;
    $count  = 0;
    foreach ($kv->getAll() as $key => $ts) {
      if ($ts >= $cutoff) {
        $count++;
      }
      else {
        $kv->delete($key);
      }
    }
    return $count;
  }

  /**
   * Whether sending to $phone right now would need a NEW slot in the daily
   * conversation cap. A number already messaged within the current window
   * doesn't need a new slot (WhatsApp only counts unique conversations), so
   * re-sends/replies to an already-open conversation are never blocked here.
   *
   * A limit of 0 (or unset) disables throttling entirely.
   */
  public function isRateLimitReached($config, string $phone = ''): bool {
    $limit = $this->getEffectiveDailyLimit($config);
    if ($limit <= 0) {
      return FALSE;
    }

    $key = $phone !== '' ? $this->blocklistKey($phone) : '';
    if ($key !== '') {
      $existingTs = \Drupal::keyValue(self::RATE_WINDOW_KV_COLLECTION)->get($key);
      if ($existingTs && $existingTs >= \Drupal::time()->getCurrentTime() - self::RATE_WINDOW_SECONDS) {
        // Already counted in the current window — sending again is free.
        return FALSE;
      }
    }

    return $this->getRolling24hConversationCount() >= $limit;
  }

  // ── Empirically-learned rate limit ───────────────────────────────────────────
  //
  // The configured "Daily conversation limit" is a guess (the admin's best
  // understanding of their WhatsApp tier). If Twilio actually rejects a send
  // with a rate-limit error code (63018/63032/63033) despite that, the real
  // ceiling is LOWER than configured — recordObservedRateLimit() captures how
  // many unique conversations we'd actually opened at that exact moment and
  // remembers it as the true ceiling until it expires (tiers can go UP too,
  // e.g. after a WhatsApp quality/volume upgrade, so this isn't permanent) or
  // until the admin clears it in Settings after confirming a tier change.

  const OBSERVED_RATE_LIMIT_STATE_KEY = 'invitation_qr.observed_rate_limit';
  const OBSERVED_RATE_LIMIT_TTL       = 30 * 86400;

  /**
   * Called whenever Twilio actually returns a rate-limit error code. Records
   * the current rolling-window count as the real observed ceiling.
   */
  public function recordObservedRateLimit(): void {
    $observed = $this->getRolling24hConversationCount();
    if ($observed <= 0) {
      return;
    }
    \Drupal::state()->set(self::OBSERVED_RATE_LIMIT_STATE_KEY, [
      'value' => $observed,
      'time'  => \Drupal::time()->getCurrentTime(),
    ]);
    $this->logger->warning('Twilio returned a rate-limit error — recording @n as the empirically observed daily conversation ceiling (used instead of the configured value if lower, until it expires or is cleared in Settings).', ['@n' => $observed]);
  }

  /**
   * Returns the observed-limit record (value + when it was recorded), or
   * NULL if none is active (never recorded, expired, or cleared).
   */
  public function getObservedRateLimit(): ?array {
    $observed = \Drupal::state()->get(self::OBSERVED_RATE_LIMIT_STATE_KEY);
    if (!$observed || empty($observed['value'])) {
      return NULL;
    }
    $age = \Drupal::time()->getCurrentTime() - ($observed['time'] ?? 0);
    if ($age >= self::OBSERVED_RATE_LIMIT_TTL) {
      return NULL;
    }
    return $observed;
  }

  public function clearObservedRateLimit(): void {
    \Drupal::state()->delete(self::OBSERVED_RATE_LIMIT_STATE_KEY);
  }

  /**
   * The limit actually enforced: whichever is lower of the admin's
   * configured value and a still-fresh empirically observed ceiling. If
   * throttling is configured OFF (0) but we've still observed a real Twilio
   * rate-limit error, the observed ceiling is used anyway — a proven wall is
   * more trustworthy than "disabled".
   */
  protected function getEffectiveDailyLimit($config): int {
    $configured = (int) ($config->get('daily_conversation_limit') ?? 250);
    $observed   = $this->getObservedRateLimit();

    if ($observed === NULL) {
      return $configured;
    }
    if ($configured <= 0) {
      return (int) $observed['value'];
    }
    return min($configured, (int) $observed['value']);
  }

  // ── Active send-batch tracking + completion notification ────────────────────
  //
  // Drupal's State API has no way to list "all keys starting with X", so we
  // can't discover which nodes have a send batch in progress just from the
  // per-node state counters (send_inv_total_*/send_access_total_*) that
  // already track batch progress. This small key-value registry mirrors
  // "there's an active batch for node N, type T" so the unattended
  // auto-resume sweep (cronSend()) knows what to check and who to notify
  // when a batch completes — same as the existing UI already does inline
  // when you click Send and it reaches "All sent successfully".

  const ACTIVE_SEND_BATCHES_KV = 'invitation_qr_active_send_batches';

  public function registerActiveSendBatch(int $nodeId, string $type, int $total): void {
    \Drupal::keyValue(self::ACTIVE_SEND_BATCHES_KV)->set($nodeId . ':' . $type, [
      'node_id' => $nodeId,
      'type'    => $type,
      'total'   => $total,
      'started' => \Drupal::time()->getCurrentTime(),
    ]);
  }

  public function clearActiveSendBatch(int $nodeId, string $type): void {
    \Drupal::keyValue(self::ACTIVE_SEND_BATCHES_KV)->delete($nodeId . ':' . $type);
  }

  public function getActiveSendBatches(): array {
    return \Drupal::keyValue(self::ACTIVE_SEND_BATCHES_KV)->getAll();
  }

  /**
   * Emails the configured notification address when a bulk send campaign
   * (invitations or access cards, for one event) has fully finished —
   * whether that happened because someone kept clicking Send, or because
   * the auto-resume URL (cronSend()) drained the rest unattended.
   */
  public function notifySendCampaignComplete(?object $node, string $type, int $total): void {
    $config = $this->configFactory->get('invitation_qr.settings');
    $to = trim((string) ($config->get('reply_notification_email') ?: ''));
    if ($to === '') {
      return;
    }

    $label     = $type === 'access' ? 'access card' : 'invitation';
    $eventName = $node ? $node->label() : '(event not found)';

    try {
      $params = [
        'subject' => "All $label sends finished — $eventName",
        'body'    => [
          "The $label send batch for \"$eventName\" has finished.",
          '',
          "Total sent in this batch: $total",
          '',
          'View guests: ' . \Drupal::request()->getSchemeAndHttpHost() . ($node ? '/admin/invitation-qr/submissions/' . $node->id() : ''),
        ],
      ];
      \Drupal::service('plugin.manager.mail')->mail(
        'invitation_qr',
        'send_campaign_complete',
        $to,
        \Drupal::languageManager()->getDefaultLanguage()->getId(),
        $params,
        NULL,
        TRUE
      );
      $this->logger->info('Send-campaign-complete email sent to @to for node @nid (@type).', [
        '@to'   => $to,
        '@nid'  => $node ? $node->id() : '?',
        '@type' => $type,
      ]);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Could not send campaign-complete notification: @msg', ['@msg' => $e->getMessage()]);
    }
  }

  // ── Twilio senders ─────────────────────────────────────────────────────────

  /**
   * Sends INVITATION card.
   * Step 1: Card template via MessagingServiceSid + ContentSid (opens session).
   * Step 2: Stamped card image via MediaUrl (session now open).
   *
   * Template resolution:
   *  1. field_invitation_template_sid on node (per-event override). NOTE: this
   *     is a separate plain-text field from field_invitation_template, which
   *     is an unrelated Webform reference field — do not confuse the two.
   *  2. default_invitation_template from module config.
   *  3. First available template (auto-fallback).
   *  4. Free-form fallback (only within existing 24hr session).
   */
  public function sendInvitationCard(string $phone, string $guestName, string $cardUrl, object $node, $config, array $submissionData = []): bool {
    if ($this->isDownloadOnly((int) $node->id())) {
      $this->logger->warning('sendInvitationCard blocked — node @nid is download-only.', ['@nid' => $node->id()]);
      return FALSE;
    }
    $templates = \Drupal\invitation_qr\Controller\TemplateManagerController::getTemplates();

    // Resolve template ID. NOTE: field_invitation_template is a Webform
    // reference field (unrelated to Twilio) — the actual per-node override
    // lives in field_invitation_template_sid, a plain text field added
    // specifically for this. Do not point this back at field_invitation_template.
    $templateId = trim($this->getNodeFieldValue($node, 'field_invitation_template_sid'));
    $this->logger->info('sendInvitationCard: node field_invitation_template_sid="@tid"', ['@tid' => $templateId]);

    if (empty($templateId) || !isset($templates[$templateId])) {
      $templateId = trim((string) ($config->get('default_invitation_template') ?: ''));
      $this->logger->info('sendInvitationCard: using default_invitation_template="@tid"', ['@tid' => $templateId]);
    }

    if ((empty($templateId) || !isset($templates[$templateId])) && !empty($templates)) {
      $templateId = array_key_first($templates);
      $this->logger->info('sendInvitationCard: auto-picked first template="@tid"', ['@tid' => $templateId]);
    }

    $template = $templates[$templateId] ?? NULL;

    $this->logger->info('sendInvitationCard: final templateId="@tid" found=@found', [
      '@tid'   => $templateId,
      '@found' => $template ? 'yes' : 'no',
    ]);

    if ($template && !empty($template['sid'])) {
      // Pass submission data so stamped_invitation_card_url token can be resolved.
      $contentVars = $this->buildContentVariables(
        $template['variables'] ?? [],
        $guestName,
        $node,
        array_merge($submissionData, ['card_type' => 'invitation'])
      );

      $sent = $this->sendViaContentSid($phone, $template['sid'], $contentVars, $config,
        array_merge($submissionData, ['card_type' => 'invitation']));

      if (!$sent) {
        $this->logger->error('Template send failed for @phone.', ['@phone' => $phone]);
        return FALSE;
      }

      return TRUE;
    }

    // No template — free-form fallback (sends text + image separately).
    $this->logger->warning('No template found — free-form fallback for @phone (node @nid).', [
      '@phone' => $phone,
      '@nid'   => $node->id(),
    ]);
    return $this->sendViaTwilio($phone, $guestName, $cardUrl, $config);
  }

  /**
   * Sends ACCESS CARD (manual only).
   *
   * Template resolution (mirrors sendInvitationCard()):
   *  1. field_access_card_template_sid on node (per-event override).
   *  2. default_access_template from module config.
   *  3. First available template (auto-fallback).
   *  4. Free-form fallback (hardcoded message + attached image — no
   *     longer a configurable setting).
   */
  public function sendAccessCard(string $phone, string $guestName, string $cardUrl, object $node, $config, array $submissionData = []): bool {
    if ($this->isDownloadOnly((int) $node->id())) {
      $this->logger->warning('sendAccessCard blocked — node @nid is download-only.', ['@nid' => $node->id()]);
      return FALSE;
    }
    $templates = \Drupal\invitation_qr\Controller\TemplateManagerController::getTemplates();

    // Resolve template ID.
    $templateId = trim($this->getNodeFieldValue($node, 'field_access_card_template_sid'));
    $this->logger->info('sendAccessCard: node field_access_card_template_sid="@tid"', ['@tid' => $templateId]);

    if (empty($templateId) || !isset($templates[$templateId])) {
      $templateId = trim((string) ($config->get('default_access_template') ?: ''));
      $this->logger->info('sendAccessCard: using default_access_template="@tid"', ['@tid' => $templateId]);
    }

    if ((empty($templateId) || !isset($templates[$templateId])) && !empty($templates)) {
      $templateId = array_key_first($templates);
      $this->logger->info('sendAccessCard: auto-picked first template="@tid"', ['@tid' => $templateId]);
    }

    $template = $templates[$templateId] ?? NULL;

    if ($template && !empty($template['sid'])) {
      $contentVars = $this->buildContentVariables(
        $template['variables'] ?? [],
        $guestName,
        $node,
        array_merge($submissionData, ['card_type' => 'access'])
      );
      return $this->sendViaContentSid($phone, $template['sid'], $contentVars, $config,
        array_merge($submissionData, ['card_type' => 'access']));
    }

    // No Content Template resolved (node override, global default, and
    // Template Manager are all empty) — this is now a hardcoded last-resort
    // fallback rather than a configurable setting, since message content is
    // meant to live entirely in Twilio Content Templates going forward.
    $messageBody = str_replace('{{Guest name}}', $guestName,
      'Dear {{Guest name}}, please find your access card attached. Present this at the event entrance. 🎟️');
    return $this->sendViaTwilio($phone, $guestName, $cardUrl, $config, $messageBody,
      array_merge($submissionData, ['card_type' => 'access']));
  }

  /**
   * Sends a Twilio approved Card template via MessagingServiceSid + ContentSid.
   *
   * CRITICAL RULES for WhatsApp Card templates:
   *  - MUST use MessagingServiceSid instead of From.
   *  - NO Body parameter (WhatsApp rejects ContentSid messages with Body).
   *  - ContentVariables JSON manually URL-encoded (not double-encoded).
   *  - To number must include whatsapp: prefix.
   */
  public function sendViaContentSid(string $phone, string $contentSid, string $contentVariables, $config, array $submissionData = []): bool {
    $accountSid        = $config->get('twilio_account_sid');
    $authToken         = $config->get('twilio_auth_token');
    $messagingService  = $config->get('twilio_messaging_service_sid') ?: 'MG398bc30d6886496c58ce1d2bfc6547be';
    $channel           = $config->get('twilio_channel') ?: 'whatsapp';

    if (!$accountSid || !$authToken) {
      $this->logger->warning('Twilio not fully configured — skipping send.');
      return FALSE;
    }

    $phone = preg_replace('/[^0-9+]/', '', $phone);
    if (!str_starts_with($phone, '+')) $phone = '+' . $phone;

    if ($this->isBlocklisted($phone)) {
      $this->logger->warning('Skipping ContentSid send to @phone — number is on the global blocklist.', ['@phone' => $phone]);
      return FALSE;
    }

    // Enforce the daily conversation cap HERE, at the lowest common send
    // layer, rather than trusting every caller to check isRateLimitReached()
    // first — sendBulkTwilio()'s legacy synchronous path and sendAdhocTwilio()
    // were calling straight through with no pre-check at all, which is how
    // the real Twilio tier limit kept getting blown through.
    if ($this->isRateLimitReached($config, $phone)) {
      $this->logger->warning('Skipping ContentSid send to @phone — daily WhatsApp conversation cap reached.', ['@phone' => $phone]);
      return FALSE;
    }

    $toNumber    = $channel === 'whatsapp' ? 'whatsapp:' . $phone : $phone;
    $callbackUrl = \Drupal::request()->getSchemeAndHttpHost() . '/invitation-qr/twilio-webhook';

    $postFields = 'MessagingServiceSid=' . urlencode($messagingService)
      . '&To=' . urlencode($toNumber)
      . '&ContentSid=' . urlencode($contentSid)
      . '&ContentVariables=' . urlencode($contentVariables)
      . '&StatusCallback=' . urlencode($callbackUrl);

    $this->logger->info('Twilio ContentSid POST — phone=@phone SID=@sid MsgSvc=@svc vars=@vars', [
      '@phone' => $phone,
      '@sid'   => $contentSid,
      '@svc'   => $messagingService,
      '@vars'  => $contentVariables,
    ]);

    $apiUrl = "https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json";
    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_POST           => TRUE,
      CURLOPT_POSTFIELDS     => $postFields,
      CURLOPT_USERPWD        => "$accountSid:$authToken",
      CURLOPT_HTTPHEADER     => [
        'Accept: application/json',
        'Content-Type: application/x-www-form-urlencoded',
      ],
      CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
      $this->logger->error('Twilio ContentSid cURL error for @phone: @err', ['@phone' => $phone, '@err' => $curlErr]);
      return FALSE;
    }

    $decoded = json_decode($response, TRUE);
    if ($httpCode >= 200 && $httpCode < 300) {
      $messageSid = $decoded['sid'] ?? '';
      $this->logger->info('Twilio template sent to @phone (SID: @sid).', [
        '@phone' => $phone,
        '@sid'   => $messageSid,
      ]);
      // This opens/renews the 24h conversation window for the daily
      // sending-rate throttle (see isRateLimitReached() above).
      $this->recordConversationOpened($phone);
      // Save the Twilio Message SID so the status callback can match it.
      if ($messageSid && !empty($submissionData['sid'])) {
        $sub = $this->entityTypeManager->getStorage('webform_submission')->load((int) $submissionData['sid']);
        if ($sub) {
          $field = ($submissionData['card_type'] ?? 'invitation') === 'access'
            ? 'access_twilio_message_sid'
            : 'inv_twilio_message_sid';
          $this->saveSubmissionField($sub, $field, $messageSid);
        }
      }
      return TRUE;
    }

    $this->logger->error('Twilio ContentSid failed for @phone (HTTP @code): @msg | Full response: @resp', [
      '@phone' => $phone,
      '@code'  => $httpCode,
      '@msg'   => $decoded['message'] ?? '',
      '@resp'  => $response,
    ]);

    // Twilio rejected the send outright (e.g. invalid number) — blocklist it
    // unless this was our own sending-rate limit being hit, or a Meta/
    // WhatsApp template-category policy block (see isPolicyBlockErrorCode()).
    $twilioErrorCode = (string) ($decoded['code'] ?? '');
    if (self::isRateLimitErrorCode($twilioErrorCode)) {
      $this->recordObservedRateLimit();
    }
    elseif (self::isPolicyBlockErrorCode($twilioErrorCode)) {
      $this->logger->notice('NOT blocklisting @phone — WhatsApp template policy block (errorCode=@code), not a bad-number signal.', ['@phone' => $phone, '@code' => $twilioErrorCode]);
    }
    elseif ($twilioErrorCode !== '') {
      $this->addToBlocklist($phone, 'Twilio API rejected ContentSid send', $twilioErrorCode, (string) $httpCode);
    }

    return FALSE;
  }

  /**
   * Sends stamped card image as free-form message with MediaUrl.
   * Must be called AFTER sendViaContentSid() opens the 24hr session.
   * Uses From number directly (not MessagingServiceSid) for image send.
   */
  public function sendCardImage(string $phone, string $cardUrl, $config): bool {
    $accountSid = $config->get('twilio_account_sid');
    $authToken  = $config->get('twilio_auth_token');
    $from       = $config->get('twilio_from');
    $channel    = $config->get('twilio_channel') ?: 'whatsapp';

    if (!$accountSid || !$authToken || !$from) {
      $this->logger->warning('Twilio not configured for image send.');
      return FALSE;
    }

    $phone = preg_replace('/[^0-9+]/', '', $phone);
    if (!str_starts_with($phone, '+')) $phone = '+' . $phone;

    if ($this->isBlocklisted($phone)) {
      $this->logger->warning('Skipping card image send to @phone — number is on the global blocklist.', ['@phone' => $phone]);
      return FALSE;
    }

    $toNumber   = $channel === 'whatsapp' ? 'whatsapp:' . $phone : $phone;
    $fromNumber = $channel === 'whatsapp' ? 'whatsapp:' . $from  : $from;

    $postFields = 'From=' . urlencode($fromNumber)
      . '&To=' . urlencode($toNumber)
      . '&MediaUrl=' . urlencode($cardUrl);

    $apiUrl = "https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json";
    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_POST           => TRUE,
      CURLOPT_POSTFIELDS     => $postFields,
      CURLOPT_USERPWD        => "$accountSid:$authToken",
      CURLOPT_HTTPHEADER     => [
        'Accept: application/json',
        'Content-Type: application/x-www-form-urlencoded',
      ],
      CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = json_decode($response, TRUE);
    if ($httpCode >= 200 && $httpCode < 300) {
      $this->logger->info('Card image sent to @phone.', ['@phone' => $phone]);
      return TRUE;
    }

    $this->logger->warning('Card image send failed for @phone: @msg', [
      '@phone' => $phone,
      '@msg'   => $decoded['message'] ?? $response,
    ]);

    $twilioErrorCode = (string) ($decoded['code'] ?? '');
    if (self::isRateLimitErrorCode($twilioErrorCode)) {
      $this->recordObservedRateLimit();
    }
    elseif (self::isPolicyBlockErrorCode($twilioErrorCode)) {
      $this->logger->notice('NOT blocklisting @phone — WhatsApp template policy block (errorCode=@code), not a bad-number signal.', ['@phone' => $phone, '@code' => $twilioErrorCode]);
    }
    elseif ($twilioErrorCode !== '') {
      $this->addToBlocklist($phone, 'Twilio API rejected card image send', $twilioErrorCode, (string) $httpCode);
    }

    return FALSE;
  }

  /**
   * Legacy free-form send — used for RSVP reminders and fallback.
   */
  public function sendViaTwilio(string $phone, string $name, string $cardUrl, $config, string $messageBody = '', array $submissionData = []): bool {
    $accountSid = $config->get('twilio_account_sid');
    $authToken  = $config->get('twilio_auth_token');
    $from       = $config->get('twilio_from');
    $channel    = $config->get('twilio_channel') ?: 'whatsapp';

    if (!$accountSid || !$authToken || !$from) {
      $this->logger->warning('Twilio not fully configured — skipping send.');
      return FALSE;
    }

    if (empty($messageBody)) {
      $template    = $config->get('twilio_message') ?: 'Hello @name, your invitation is ready.';
      $messageBody = trim(preg_replace('/\s+/', ' ', str_replace(
        ['@name', '@url', '{{Guest name}}'],
        [$name, '', $name],
        $template
      )));
    }

    $phone = preg_replace('/[^0-9+]/', '', $phone);
    if (!str_starts_with($phone, '+')) $phone = '+' . $phone;

    // Global blocklist: skip numbers that previously had a genuine delivery
    // failure (bad number, blocked, opted out, etc). Numbers that only ever
    // failed due to hitting our own sending-rate limit are NOT blocklisted —
    // see isRateLimitErrorCode() / addToBlocklist() above.
    if ($this->isBlocklisted($phone)) {
      $this->logger->warning('Skipping send to @phone — number is on the global blocklist (previous delivery failure).', ['@phone' => $phone]);
      return FALSE;
    }

    // Same daily-cap enforcement as sendViaContentSid() — this legacy
    // free-form path is reachable directly from RSVP reminders, ad-hoc
    // messages, and the no-template fallback, none of which previously
    // checked the limit or counted toward it (see recordConversationOpened()
    // call added below). That gap is why real usage could sail past the
    // configured/observed WhatsApp tier ceiling.
    if ($this->isRateLimitReached($config, $phone)) {
      $this->logger->warning('Skipping send to @phone — daily WhatsApp conversation cap reached.', ['@phone' => $phone]);
      return FALSE;
    }

    $toNumber    = $channel === 'whatsapp' ? 'whatsapp:' . $phone : $phone;
    $fromNumber  = $channel === 'whatsapp' ? 'whatsapp:' . $from  : $from;
    $callbackUrl = \Drupal::request()->getSchemeAndHttpHost() . '/invitation-qr/twilio-webhook';

    $postFields = 'From=' . urlencode($fromNumber)
      . '&To=' . urlencode($toNumber)
      . '&Body=' . urlencode($messageBody)
      . '&StatusCallback=' . urlencode($callbackUrl);
    if ($cardUrl) {
      $postFields .= '&MediaUrl=' . urlencode($cardUrl);
    }

    $apiUrl = "https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json";
    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_POST           => TRUE,
      CURLOPT_POSTFIELDS     => $postFields,
      CURLOPT_USERPWD        => "$accountSid:$authToken",
      CURLOPT_HTTPHEADER     => [
        'Accept: application/json',
        'Content-Type: application/x-www-form-urlencoded',
      ],
      CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
      $this->logger->error('Twilio cURL error for @phone: @err', ['@phone' => $phone, '@err' => $curlErr]);
      return FALSE;
    }

    $decoded = json_decode($response, TRUE);
    if ($httpCode >= 200 && $httpCode < 300) {
      $messageSid = $decoded['sid'] ?? '';
      $this->logger->info('Twilio sent to @phone (SID: @sid).', [
        '@phone' => $phone,
        '@sid'   => $messageSid,
      ]);
      // This was previously ONLY called from sendViaContentSid(), so any
      // send that went through this legacy free-form path (RSVP reminders,
      // ad-hoc messages, no-template fallback) opened a real WhatsApp
      // conversation without ever counting toward the daily cap.
      $this->recordConversationOpened($phone);
      // Save Message SID for status callback matching.
      if ($messageSid && !empty($submissionData['sid'])) {
        $sub = $this->entityTypeManager->getStorage('webform_submission')->load((int) $submissionData['sid']);
        if ($sub) {
          $field = ($submissionData['card_type'] ?? 'invitation') === 'access'
            ? 'access_twilio_message_sid'
            : 'inv_twilio_message_sid';
          $this->saveSubmissionField($sub, $field, $messageSid);
        }
      }
      return TRUE;
    }

    $this->logger->error('Twilio failed for @phone (HTTP @code): @msg', [
      '@phone' => $phone,
      '@code'  => $httpCode,
      '@msg'   => $decoded['message'] ?? $response,
    ]);

    $twilioErrorCode = (string) ($decoded['code'] ?? '');
    if (self::isRateLimitErrorCode($twilioErrorCode)) {
      $this->recordObservedRateLimit();
    }
    elseif (self::isPolicyBlockErrorCode($twilioErrorCode)) {
      $this->logger->notice('NOT blocklisting @phone — WhatsApp template policy block (errorCode=@code), not a bad-number signal.', ['@phone' => $phone, '@code' => $twilioErrorCode]);
    }
    elseif ($twilioErrorCode !== '') {
      $this->addToBlocklist($phone, 'Twilio API rejected send', $twilioErrorCode, (string) $httpCode);
    }

    return FALSE;
  }

  // ── Send state (three states: unsent → sending → sent) ───────────────────
  //
  // We use Drupal State (key/value store) as a lightweight lock so that:
  //  - Clicking Send twice only queues one job (idempotency)
  //  - A server crash mid-send leaves state='sending' so the UI shows
  //    "In Progress" rather than "Unsent", preventing automatic re-sends
  //  - Only an explicit admin action (Retry) can move sending → unsent

  /**
   * State key for invitation send lock.
   */
  protected function invSendStateKey(int $sid): string {
    return 'invitation_qr.inv_send.' . $sid;
  }

  /**
   * State key for access card send lock.
   */
  protected function accessSendStateKey(int $sid): string {
    return 'invitation_qr.access_send.' . $sid;
  }

  /**
   * Get invitation send state for a submission.
   * Returns: 'unsent' | 'sending' | 'sent'
   */
  public function getInvSendState(int $sid): string {
    $sent = \Drupal::database()->select('webform_submission_data', 'w')
      ->fields('w', ['value'])
      ->condition('sid', $sid)
      ->condition('name', 'twilio_sent')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute()
      ->fetchField();
    // Both 'yes' and 'failed' are terminal — neither gets re-queued.
    if ($sent === 'yes') return 'sent';
    if ($sent === 'failed') return 'failed';

    $lock = \Drupal::state()->get($this->invSendStateKey($sid), 'unsent');
    return $lock;
  }

  /**
   * Get access card send state for a submission.
   * Returns: 'unsent' | 'sending' | 'sent'
   */
  public function getAccessSendState(int $sid): string {
    $sent = \Drupal::database()->select('webform_submission_data', 'w')
      ->fields('w', ['value'])
      ->condition('sid', $sid)
      ->condition('name', 'access_card_sent')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute()
      ->fetchField();
    // Both 'yes' and 'failed' are terminal — neither gets re-queued.
    if ($sent === 'yes') return 'sent';
    if ($sent === 'failed') return 'failed';

    $lock = \Drupal::state()->get($this->accessSendStateKey($sid), 'unsent');
    return $lock;
  }

  /**
   * Reset invitation send state back to 'unsent' (admin retry action).
   */
  public function resetInvSendState(int $sid): void {
    \Drupal::state()->delete($this->invSendStateKey($sid));
  }

  /**
   * Reset access card send state back to 'unsent' (admin retry action).
   */
  public function resetAccessSendState(int $sid): void {
    \Drupal::state()->delete($this->accessSendStateKey($sid));
  }

  /**
   * Clear the DB twilio_sent flag so a resend is permitted.
   * Only used for deliberate manual resend — not called automatically.
   */
  public function clearInvSentFlag(WebformSubmissionInterface $submission): void {
    \Drupal::database()->delete('webform_submission_data')
      ->condition('sid', $submission->id())
      ->condition('name', 'twilio_sent')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute();
    $this->logger->info('Invitation sent flag cleared for sid=@sid (manual resend).', [
      '@sid' => $submission->id(),
    ]);
  }

  /**
   * Clear the DB access_card_sent flag so a resend is permitted.
   * Only used for deliberate manual resend — not called automatically.
   */
  public function clearAccessSentFlag(WebformSubmissionInterface $submission): void {
    \Drupal::database()->delete('webform_submission_data')
      ->condition('sid', $submission->id())
      ->condition('name', 'access_card_sent')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute();
    $this->logger->info('Access card sent flag cleared for sid=@sid (manual resend).', [
      '@sid' => $submission->id(),
    ]);
  }

  /**
   * Force-resend an invitation regardless of current state.
   * Clears both the DB sent flag and the State lock, then queues a fresh job.
   * Returns FALSE only if the submission or card file is missing.
   */
  public function resendInvitation(int $sid): bool {
    $sub = $this->entityTypeManager->getStorage('webform_submission')->load($sid);
    if (!$sub) return FALSE;

    // Clear DB sent flag and State lock so queueInvitationSend sees 'unsent'.
    $this->clearInvSentFlag($sub);
    $this->resetInvSendState($sid);

    return $this->queueInvitationSend($sid);
  }

  /**
   * Force-resend an access card regardless of current state.
   * Clears both the DB sent flag and the State lock, then queues a fresh job.
   */
  public function resendAccessCard(int $sid): bool {
    $sub = $this->entityTypeManager->getStorage('webform_submission')->load($sid);
    if (!$sub) return FALSE;

    $this->clearAccessSentFlag($sub);
    $this->resetAccessSendState($sid);

    return $this->queueAccessCardSend($sid);
  }

  /**
   * Validates a phone number before sending.
   *
   * Rules:
   * - Empty or just '+' → invalid
   * - Nigerian numbers (start with 234) must be exactly 13 digits
   * - US/Canada numbers (start with 1, 11 digits) → skipped (94% failure rate)
   * - International numbers → must be 11–15 digits total
   *   (country code + subscriber number, minimum 11 digits)
   */
  protected function isValidPhone(string $phone): bool {
    $phone  = trim($phone);
    $digits = preg_replace('/[^0-9]/', '', $phone);

    // Empty or no digits at all.
    if (empty($digits)) return FALSE;

    // Nigerian numbers must be exactly 13 digits (234 + 10 digit number).
    if (str_starts_with($digits, '234')) {
      return strlen($digits) === 13;
    }

    // US/Canada numbers — skip entirely (WhatsApp delivery fails ~94%).
    if (str_starts_with($digits, '1') && strlen($digits) === 11) {
      return FALSE;
    }

    // All other international numbers must be 11–15 digits total.
    // 11 minimum: 2-digit country code + 9-digit subscriber number.
    // 15 maximum: ITU-T E.164 standard limit.
    return strlen($digits) >= 11 && strlen($digits) <= 15;
  }

  /**
   * Queue a single invitation send job.
   * Idempotent — if state is already 'sending' or 'sent', does nothing.
   * Returns FALSE if job was skipped (already queued or sent).
   */
  public function queueInvitationSend(int $sid): bool {
    // Download-only events never send anything.
    if ($this->isDownloadOnlySubmission($sid)) {
      $this->logger->info('Inv send skipped for sid=@sid — event is download-only.', ['@sid' => $sid]);
      return FALSE;
    }

    // Validate phone number before queuing — blocks empty/invalid numbers.
    $phone = \Drupal::database()->select('webform_submission_data', 'w')
      ->fields('w', ['value'])
      ->condition('sid', $sid)
      ->condition('name', 'phone_number')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute()
      ->fetchField() ?: '';

    if (!$this->isValidPhone($phone)) {
      $this->logger->warning(
        'Inv send skipped for sid=@sid — invalid/empty phone number: "@phone".',
        ['@sid' => $sid, '@phone' => $phone]
      );
      return FALSE;
    }

    $state = $this->getInvSendState($sid);
    if ($state !== 'unsent') {
      $this->logger->info('Inv send skipped for sid=@sid (state=@state).', [
        '@sid'   => $sid,
        '@state' => $state,
      ]);
      return FALSE;
    }
    // Mark as 'sending' BEFORE queuing so a second click is blocked immediately.
    \Drupal::state()->set($this->invSendStateKey($sid), 'sending');
    $this->queueFactory->get(self::SEND_QUEUE_NAME)->createItem([
      'type' => 'invitation',
      'sid'  => $sid,
    ]);
    $this->logger->info('Invitation send queued for sid=@sid.', ['@sid' => $sid]);
    return TRUE;
  }

  /**
   * Queue a single access card send job.
   * Idempotent — if state is already 'sending' or 'sent', does nothing.
   */
  public function queueAccessCardSend(int $sid): bool {
    // Download-only events never send anything.
    if ($this->isDownloadOnlySubmission($sid)) {
      $this->logger->info('Access send skipped for sid=@sid — event is download-only.', ['@sid' => $sid]);
      return FALSE;
    }

    // Validate phone number before queuing — blocks empty/invalid numbers.
    $phone = \Drupal::database()->select('webform_submission_data', 'w')
      ->fields('w', ['value'])
      ->condition('sid', $sid)
      ->condition('name', 'phone_number')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute()
      ->fetchField() ?: '';

    if (!$this->isValidPhone($phone)) {
      $this->logger->warning(
        'Access send skipped for sid=@sid — invalid/empty phone number: "@phone".',
        ['@sid' => $sid, '@phone' => $phone]
      );
      return FALSE;
    }

    $state = $this->getAccessSendState($sid);
    if ($state !== 'unsent') {
      $this->logger->info('Access send skipped for sid=@sid (state=@state).', [
        '@sid'   => $sid,
        '@state' => $state,
      ]);
      return FALSE;
    }
    \Drupal::state()->set($this->accessSendStateKey($sid), 'sending');
    $this->queueFactory->get(self::SEND_QUEUE_NAME)->createItem([
      'type' => 'access',
      'sid'  => $sid,
    ]);
    $this->logger->info('Access card send queued for sid=@sid.', ['@sid' => $sid]);
    return TRUE;
  }

  /**
   * Process a single send queue item.
   * Called by the InvitationQrSendWorker QueueWorker plugin.
   */
  public function processSendQueueItem(array $item): void {
    $sid  = (int) ($item['sid'] ?? 0);
    $type = $item['type'] ?? '';

    if (!$sid || !in_array($type, ['invitation', 'access'])) {
      $this->logger->error('Invalid send queue item: @data', ['@data' => json_encode($item)]);
      return;
    }

    $sub = $this->entityTypeManager->getStorage('webform_submission')->load($sid);
    if (!$sub) {
      $this->logger->error('Send queue: submission @sid not found.', ['@sid' => $sid]);
      // Submission deleted — clear lock so it does not block forever.
      if ($type === 'invitation') $this->resetInvSendState($sid);
      else $this->resetAccessSendState($sid);
      return;
    }

    // Double-check DB sent flag before sending — catches the case where
    // the item was queued twice (e.g. crash before deleteItem() was called
    // but after Twilio API succeeded and wrote the sent flag).
    if ($type === 'invitation') {
      $alreadySent = \Drupal::database()->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $sid)
        ->condition('name', 'twilio_sent')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField();
      if ($alreadySent === 'yes') {
        $this->logger->info('Send queue: invitation already sent for sid=@sid — skipping duplicate.', ['@sid' => $sid]);
        \Drupal::state()->delete($this->invSendStateKey($sid));
        return;
      }
    }

    if ($type === 'access') {
      $alreadySent = \Drupal::database()->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $sid)
        ->condition('name', 'access_card_sent')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField();
      if ($alreadySent === 'yes') {
        $this->logger->info('Send queue: access card already sent for sid=@sid — skipping duplicate.', ['@sid' => $sid]);
        \Drupal::state()->delete($this->accessSendStateKey($sid));
        return;
      }
    }

    $config = $this->configFactory->get('invitation_qr.settings');
    $data   = $sub->getData();
    $node   = $this->findParentNode($sub);

    // Item queued before the event was switched to download-only — drop it
    // and roll the guest back to 'unsent' rather than sending.
    if ($node && $this->isDownloadOnly((int) $node->id())) {
      $this->logger->info('Send queue: sid=@sid dropped — event is download-only.', ['@sid' => $sid]);
      if ($type === 'invitation') $this->resetInvSendState($sid);
      else $this->resetAccessSendState($sid);
      return;
    }

    // Daily WhatsApp sending-rate throttle: if we're at the cap for the
    // current rolling 24h window, stop here WITHOUT marking this guest as
    // "failed" — roll their state back to 'unsent' so they're picked up
    // automatically the next time "Send All" is clicked (or immediately, once
    // the window has room again), and stop the whole batch run so we don't
    // burn through the rest of the queue only to hit the same wall.
    if ($this->isRateLimitReached($config, $data['phone_number'] ?? '')) {
      $this->logger->warning('Send queue: daily WhatsApp conversation limit reached — pausing. sid=@sid will retry automatically later.', ['@sid' => $sid]);
      if ($type === 'invitation') $this->resetInvSendState($sid);
      else $this->resetAccessSendState($sid);
      throw new \Drupal\Core\Queue\SuspendQueueException('Daily WhatsApp conversation limit reached.');
    }

    if ($type === 'invitation') {
      // A stamped/raw card image is no longer a hard requirement — a node
      // with no invitation_card field relies entirely on its Twilio Content
      // Template (own approved image, or text-only) plus the guest-name
      // variable. If a stamped card WAS produced, use it; otherwise send
      // with an empty card URL and let sendInvitationCard()/sendViaTwilio()
      // decide (both already tolerate an empty cardUrl).
      $fid = $data['stamped_card_fid'] ?? NULL;
      $cardUrl = '';
      if ($fid) {
        $file = $this->entityTypeManager->getStorage('file')->load($fid);
        if ($file) {
          $cardUrl = $this->getAbsoluteFileUrl($file->getFileUri());
        }
        else {
          $this->logger->warning('Send queue: invitation card file missing for sid=@sid — sending without card image.', ['@sid' => $sid]);
        }
      }
      else {
        $this->logger->info('Send queue: no stamped invitation card for sid=@sid — sending via template/text without a card image.', ['@sid' => $sid]);
      }

      $dataWithSid = array_merge($data, ['sid' => $sid]);
      $ok = $node
        ? $this->sendInvitationCard(
            $data['phone_number'] ?? '',
            self::guestName($data),
            $cardUrl,
            $node, $config, $dataWithSid
          )
        : $this->sendViaTwilio(
            $data['phone_number'] ?? '',
            self::guestName($data),
            $cardUrl,
            $config
          );

      if ($ok) {
        // Write DB flag FIRST before clearing state lock.
        $this->saveSubmissionField($sub, 'twilio_sent', 'yes');
        \Drupal::state()->delete($this->invSendStateKey($sid));
        $this->logger->info('Invitation sent and marked for sid=@sid.', ['@sid' => $sid]);
      }
      else {
        // Send failed — write 'failed' as the sent flag so this submission
        // is NEVER re-queued automatically on future batch clicks.
        // Admin must use Resend button (which clears this flag) to retry.
        $this->saveSubmissionField($sub, 'twilio_sent', 'failed');
        \Drupal::state()->delete($this->invSendStateKey($sid));
        $this->logger->error('Invitation send failed for sid=@sid — marked as failed to prevent re-queue.', ['@sid' => $sid]);
      }
    }

    if ($type === 'access') {
      // Preferred: a QR-stamped access card image. Fallback: the bare QR
      // code PNG itself (qr_fid, saved unconditionally in processSubmission
      // regardless of whether an access_card image exists) — a node with
      // no access_card field still needs the guest to receive a scannable
      // QR, it just won't have a branded background.
      $accessFid = \Drupal::database()->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $sid)
        ->condition('name', 'access_card_fid')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField();

      $usedFallbackQr = FALSE;
      if (!$accessFid) {
        $accessFid = $data['qr_fid'] ?? \Drupal::database()->select('webform_submission_data', 'w')
          ->fields('w', ['value'])
          ->condition('sid', $sid)
          ->condition('name', 'qr_fid')
          ->condition('property', '')->condition('delta', 0)
          ->execute()->fetchField();
        $usedFallbackQr = TRUE;
      }

      if (!$accessFid) {
        $this->logger->warning('Send queue: no access card or QR fid for sid=@sid.', ['@sid' => $sid]);
        $this->resetAccessSendState($sid);
        return;
      }
      $file = $this->entityTypeManager->getStorage('file')->load((int) $accessFid);
      if (!$file) {
        $this->logger->error('Send queue: access/QR file missing for sid=@sid.', ['@sid' => $sid]);
        $this->resetAccessSendState($sid);
        return;
      }
      if ($usedFallbackQr) {
        $this->logger->info('Send queue: no access card image for sid=@sid — sending bare QR code instead.', ['@sid' => $sid]);
      }
      $dataWithSid = array_merge($data, ['sid' => $sid]);
      $ok = $node
        ? $this->sendAccessCard(
            $data['phone_number'] ?? '',
            self::guestName($data),
            $this->getAbsoluteFileUrl($file->getFileUri()),
            $node, $config, $dataWithSid
          )
        : $this->sendViaTwilio(
            $data['phone_number'] ?? '',
            self::guestName($data),
            $this->getAbsoluteFileUrl($file->getFileUri()),
            $config
          );

      if ($ok) {
        // Write DB flag FIRST — ground truth for duplicate detection.
        $this->saveSubmissionField($sub, 'access_card_sent', 'yes');
        \Drupal::state()->delete($this->accessSendStateKey($sid));
        $this->logger->info('Access card sent and marked for sid=@sid.', ['@sid' => $sid]);
      }
      else {
        // Send failed — write 'failed' as the sent flag so this submission
        // is NEVER re-queued automatically on future batch clicks.
        // Admin must use Resend button (which clears this flag) to retry.
        $this->saveSubmissionField($sub, 'access_card_sent', 'failed');
        \Drupal::state()->delete($this->accessSendStateKey($sid));
        $this->logger->error('Access card send failed for sid=@sid — marked as failed to prevent re-queue.', ['@sid' => $sid]);
      }
    }
  }

  // ── Check-in ───────────────────────────────────────────────────────────────

  public function recordCheckin(WebformSubmissionInterface $submission): void {
    $this->saveSubmissionField($submission, 'checkin', 'yes');
    $this->saveSubmissionField($submission, 'checkin_time', (string) \Drupal::time()->getCurrentTime());
    $this->logger->info('Guest checked in for submission @sid.', ['@sid' => $submission->id()]);
  }

  public function isCheckedIn(WebformSubmissionInterface $submission): bool {
    $val = \Drupal::database()->select('webform_submission_data', 'w')
      ->fields('w', ['value'])
      ->condition('sid', $submission->id())
      ->condition('name', 'checkin')
      ->condition('property', '')
      ->condition('delta', 0)
      ->execute()
      ->fetchField();
    return $val === 'yes';
  }

  // ── URL helper ─────────────────────────────────────────────────────────────

  public function getAbsoluteFileUrl(string $fileUri): string {
    return \Drupal::service('file_url_generator')->generateAbsoluteString($fileUri);
  }

  // ── DB helpers ─────────────────────────────────────────────────────────────

  public function saveSubmissionField(WebformSubmissionInterface $submission, string $fieldName, $value): void {
    $db = \Drupal::database();

    try {
      $exists = $db->select('webform_submission_data', 'w')
        ->fields('w', ['sid'])
        ->condition('sid', $submission->id())
        ->condition('name', $fieldName)
        ->condition('property', '')
        ->condition('delta', 0)
        ->execute()
        ->fetchField();

      if ($exists) {
        $db->update('webform_submission_data')
          ->fields(['value' => (string) $value])
          ->condition('sid', $submission->id())
          ->condition('name', $fieldName)
          ->condition('property', '')
          ->condition('delta', 0)
          ->execute();
      }
      else {
        $db->insert('webform_submission_data')
          ->fields([
            'webform_id' => $submission->getWebform()->id(),
            'sid'        => $submission->id(),
            'name'       => $fieldName,
            'property'   => '',
            'delta'      => 0,
            'value'      => (string) $value,
          ])
          ->execute();
      }

      // This writes straight to the webform_submission_data table, bypassing
      // the Entity API entirely — so Drupal's entity static/persistent cache
      // never learns the submission changed. Without this, any code that
      // later loads this submission (e.g. the RSVP Dashboard) can get back a
      // cached WebformSubmission object whose data array still has the old
      // value, even though the database itself is already up to date. This
      // was the root cause of confirmed webhook saves not showing up in the
      // RSVP Dashboard until something else happened to clear the cache.
      $this->entityTypeManager->getStorage('webform_submission')->resetCache([$submission->id()]);
    }
    catch (\Throwable $e) {
      $this->logger->error(
        'saveSubmissionField failed for sid=@sid field=@field: @msg',
        ['@sid' => $submission->id(), '@field' => $fieldName, '@msg' => $e->getMessage()]
      );
      throw $e;
    }
  }

  /**
   * Appends one message to a guest's full conversation history so staff can
   * see every previous reply, not just the latest one (last_reply_body only
   * ever holds the single most recent message and gets overwritten each
   * time). Call this for every inbound guest reply and every outbound
   * ad-hoc/manual message sent to that guest.
   */
  public function logReply(WebformSubmissionInterface $submission, string $direction, string $message, string $phone = ''): void {
    if (trim($message) === '') {
      return;
    }
    try {
      $node = $this->findParentNode($submission);
      \Drupal::database()->insert('invitation_qr_replies')
        ->fields([
          'sid'       => $submission->id(),
          'nid'       => $node ? $node->id() : NULL,
          'phone'     => $phone ?: (string) ($submission->getData()['phone_number'] ?? ''),
          'direction' => $direction === 'out' ? 'out' : 'in',
          'message'   => $message,
          'created'   => \Drupal::time()->getCurrentTime(),
        ])
        ->execute();
    }
    catch (\Throwable $e) {
      // Never let history logging break the actual reply-handling flow.
      $this->logger->error(
        'logReply failed for sid=@sid: @msg',
        ['@sid' => $submission->id(), '@msg' => $e->getMessage()]
      );
    }
  }

  /**
   * Returns a guest's full message history, oldest first.
   */
  public function getReplyHistory(int $sid): array {
    return \Drupal::database()->select('invitation_qr_replies', 'r')
      ->fields('r', ['direction', 'message', 'created'])
      ->condition('sid', $sid)
      ->orderBy('created', 'ASC')
      ->orderBy('id', 'ASC')
      ->execute()
      ->fetchAll();
  }

  /**
   * Returns total logged-message counts (inbound + outbound) per submission,
   * in a single batched query — [sid => count].
   *
   * This is deliberately NOT based on the `rsvp_reply_count` submission
   * field: that field is only incremented for recognised yes/no replies
   * (see TwilioWebhookController::incrementReplyCount()), so it never moves
   * for guests who only send free-text messages — which is now the normal
   * case whenever RSVP auto-handling is turned off. Counting rows in
   * invitation_qr_replies instead reads from the single source of truth
   * (every message actually logged by logReply()), so it stays correct
   * regardless of whether RSVP matching is on.
   */
  public function getReplyCounts(array $sids): array {
    $sids = array_values(array_unique(array_filter(array_map('intval', $sids))));
    if (!$sids) {
      return [];
    }
    $query = \Drupal::database()->select('invitation_qr_replies', 'r');
    $query->addField('r', 'sid');
    $query->addExpression('COUNT(*)', 'cnt');
    $query->condition('r.sid', $sids, 'IN');
    $query->groupBy('r.sid');
    return array_map('intval', $query->execute()->fetchAllKeyed(0, 1));
  }

  /**
   * Finds a guest's webform submission by phone number, trying a handful of
   * common formatting variants (with/without +, with/without country code,
   * last-10-digits) so minor formatting differences between what a guest
   * typed at signup and what shows up on an inbound/outbound message don't
   * cause a miss. Mirrors TwilioWebhookController::findSubmissionByPhone()'s
   * matching logic, exposed here so other callers (e.g. the admin ad-hoc
   * reply form) can look a guest up by phone too, without requiring a
   * manually-supplied submission ID.
   */
  public function findSubmissionByPhone(string $phone, string $webformId = ''): ?WebformSubmissionInterface {
    $db     = \Drupal::database();
    $digits = preg_replace('/[^0-9]/', '', $phone);

    $variants = array_unique(array_filter([
      $phone,
      $digits,
      ltrim($phone, '+'),
      (str_starts_with($digits, '234') && strlen($digits) === 13)
        ? '0' . substr($digits, 3) : '',
      (str_starts_with($digits, '0') && strlen($digits) === 11)
        ? '+234' . substr($digits, 1) : '',
      strlen($digits) > 10 ? substr($digits, -10) : '',
    ]));

    if (!$webformId) {
      $webformId = $this->configFactory->get('invitation_qr.settings')->get('webform_id') ?: 'invitation_webform';
    }

    foreach ($variants as $variant) {
      $sid = $db->select('webform_submission_data', 'wsd')
        ->fields('wsd', ['sid'])
        ->condition('wsd.name', 'phone_number')
        ->condition('wsd.value', '%' . $db->escapeLike($variant) . '%', 'LIKE')
        ->range(0, 1)
        ->execute()
        ->fetchField();

      if ($sid) {
        $sub = $this->entityTypeManager->getStorage('webform_submission')->load($sid);
        if ($sub && $sub->getWebform()->id() === $webformId) {
          return $sub;
        }
      }
    }

    return NULL;
  }

  // ── QR helpers ─────────────────────────────────────────────────────────────

  public function generateToken(string $phone, string $uuid): string {
    return strtoupper(substr(hash('sha256', $phone . $uuid), 0, 12));
  }

  public function generateQrPng(string $content, int $size = 150): string {
    // endroid/qr-code's Builder API is NOT consistent across the versions
    // that end up installed on different sites:
    //  - some releases expose a fluent method-chain API:
    //      Builder::create()->writer(...)->data(...)->...->build()
    //  - others only support configuring everything via named constructor
    //    arguments instead:
    //      new Builder(writer: ..., data: ..., ...)->build()
    // Detect which shape is actually available at runtime — via
    // method_exists()/reflection — rather than assuming a specific
    // installed version, so QR generation keeps working regardless of
    // which endroid/qr-code release a given site has installed.
    if (method_exists(Builder::class, 'writer')) {
      // Fluent method-chain API.
      $builder = method_exists(Builder::class, 'create') ? Builder::create() : new Builder();
      $result = $builder
        ->writer(new PngWriter())
        ->data($content)
        ->encoding(new Encoding('UTF-8'))
        ->errorCorrectionLevel(ErrorCorrectionLevel::High)
        ->size($size)
        ->margin(10)
        ->roundBlockSizeMode(RoundBlockSizeMode::Margin)
        ->build();
    }
    else {
      // Named-constructor-argument API. Only pass the arguments the
      // installed constructor actually declares, so this degrades
      // gracefully if a given release's parameter set differs slightly.
      $available = [];
      try {
        foreach ((new \ReflectionMethod(Builder::class, '__construct'))->getParameters() as $param) {
          $available[$param->getName()] = TRUE;
        }
      }
      catch (\ReflectionException $e) {
        $available = [];
      }

      $args = [];
      if (isset($available['writer'])) {
        $args['writer'] = new PngWriter();
      }
      if (isset($available['data'])) {
        $args['data'] = $content;
      }
      if (isset($available['encoding'])) {
        $args['encoding'] = new Encoding('UTF-8');
      }
      if (isset($available['errorCorrectionLevel'])) {
        $args['errorCorrectionLevel'] = ErrorCorrectionLevel::High;
      }
      if (isset($available['size'])) {
        $args['size'] = $size;
      }
      if (isset($available['margin'])) {
        $args['margin'] = 10;
      }
      if (isset($available['roundBlockSizeMode'])) {
        $args['roundBlockSizeMode'] = RoundBlockSizeMode::Margin;
      }

      $builder = new Builder(...$args);
      $result = $builder->build();
    }
    return $result->getString();
  }

  public function calculatePosition(string $pos, int $cW, int $cH, int $qW, int $qH, int $margin): array {
    if ($pos === 'top-left')    return [$margin, $margin];
    if ($pos === 'top-right')   return [$cW - $qW - $margin, $margin];
    if ($pos === 'bottom-left') return [$margin, $cH - $qH - $margin];
    if ($pos === 'center')      return [intdiv($cW - $qW, 2), intdiv($cH - $qH, 2)];
    return [$cW - $qW - $margin, $cH - $qH - $margin];
  }

  // ── Lookup helpers ─────────────────────────────────────────────────────────

  public function findSubmissionByToken(string $token): ?WebformSubmissionInterface {
    $sid = \Drupal::database()->select('webform_submission_data', 'wsd')
      ->fields('wsd', ['sid'])
      ->condition('wsd.name', 'guest_token')
      ->condition('wsd.value', $token)
      ->condition('wsd.property', '')
      ->condition('wsd.delta', 0)
      ->range(0, 1)
      ->execute()
      ->fetchField();

    $sub = $sid ? $this->entityTypeManager->getStorage('webform_submission')->load($sid) : NULL;
    // A virtual participant's token is not a valid physical pass.
    return ($sub && self::isPhysicalParticipant($sub->getData())) ? $sub : NULL;
  }

  public function findParentNode(WebformSubmissionInterface $submission): ?object {
    $sourceEntity = $submission->getSourceEntity();
    if ($sourceEntity && $sourceEntity->getEntityTypeId() === 'node'
      && in_array($sourceEntity->bundle(), $this->managedNodeTypes(), TRUE)) {
      return $sourceEntity;
    }

    // Extra webform attached to an event in Event Card Settings.
    $mappedNid = $this->webformEventMap()[$submission->getWebform()->id()] ?? NULL;
    if ($mappedNid && ($mapped = $this->entityTypeManager->getStorage('node')->load((int) $mappedNid))) {
      return $mapped;
    }

    if ($sourceEntity && $sourceEntity->getEntityTypeId() === 'node') {
      return $sourceEntity;
    }

    $config   = $this->configFactory->get('invitation_qr.settings');
    $nodeType = $config->get('node_type') ?: 'invitation';

    $nids = $this->entityTypeManager->getStorage('node')
      ->getQuery()
      ->condition('type', $nodeType)
      ->accessCheck(FALSE)
      ->execute();

    return $nids
      ? $this->entityTypeManager->getStorage('node')->load(reset($nids))
      : NULL;
  }

  /**
   * The node's guests: submissions to its own webform made on this node,
   * plus every submission of any extra webform attached to it.
   *
   * Virtual participants are left out unless $includeVirtual is TRUE.
   */
  public function getSubmissionsForNode(int $nodeId, bool $includeVirtual = FALSE): array {
    $node      = $this->entityTypeManager->getStorage('node')->load($nodeId);
    $webformId = $node
      ? $this->webformIdForNode($node)
      : $this->configFactory->get('invitation_qr.settings')->get('webform_id');
    $extra     = $node ? $this->extraWebformsForNode($node) : [];

    $query = $this->entityTypeManager->getStorage('webform_submission')->getQuery()
      ->sort('created', 'ASC')
      ->accessCheck(FALSE);
    $own = $query->andConditionGroup()
      ->condition('webform_id', $webformId)
      ->condition('entity_type', 'node')
      ->condition('entity_id', $nodeId);
    if ($extra) {
      $query->condition($query->orConditionGroup()->condition($own)->condition('webform_id', $extra, 'IN'));
    }
    else {
      $query->condition($own);
    }
    $sids = $query->execute();

    $subs = $sids ? $this->entityTypeManager->getStorage('webform_submission')->loadMultiple($sids) : [];
    if ($includeVirtual) {
      return $subs;
    }
    return array_filter($subs, fn($s) => self::isPhysicalParticipant($s->getData()));
  }

  /** Number of virtual participants on a node (shown, never processed). */
  public function countVirtualForNode(int $nodeId): int {
    $all = $this->getSubmissionsForNode($nodeId, TRUE);
    return count(array_filter($all, fn($s) => !self::isPhysicalParticipant($s->getData())));
  }

}
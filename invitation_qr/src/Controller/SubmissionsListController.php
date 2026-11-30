<?php

namespace Drupal\invitation_qr\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\invitation_qr\Service\InvitationQrService;
use Drupal\invitation_qr\Service\InvitationZipService;
use Drupal\Core\Render\Markup;
use Drupal\node\NodeInterface;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin UI controller for Invitation QR.
 */
class SubmissionsListController extends ControllerBase {

  protected InvitationQrService $qrService;
  protected InvitationZipService $zipService;

  public function __construct(InvitationQrService $qrService, InvitationZipService $zipService) {
    $this->qrService  = $qrService;
    $this->zipService = $zipService;
  }

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('invitation_qr.qr_service'),
      $container->get('invitation_qr.zip_service')
    );
  }

  // ══════════════════════════════════════════════════════════════════════════
  // All Events list
  // ══════════════════════════════════════════════════════════════════════════

  public function allEvents(Request $request): array {
    $config   = $this->config('invitation_qr.settings');
    $nodeTypes = $this->qrService->managedNodeTypes();
    $search    = trim($request->query->get('search', ''));

    $query = $this->entityTypeManager()->getStorage('node')
      ->getQuery()
      ->condition('type', $nodeTypes, 'IN')
      ->condition('status', 1)
      ->sort('created', 'DESC')
      ->accessCheck(TRUE);

    if ($search) {
      $query->condition('title', '%' . $search . '%', 'LIKE');
    }

    // 25 per page — guest counts below are only worked out for the events
    // on the current page, so the list stays fast as events pile up.
    $perPage    = 25;
    $totalCount = (int) (clone $query)->count()->execute();
    $query->pager($perPage);

    $nids  = $query->execute();
    $nodes = $nids ? $this->entityTypeManager()->getStorage('node')->loadMultiple($nids) : [];

    $build = [];
    $build['search_form'] = $this->buildSearchForm(
      Url::fromRoute('invitation_qr.all_events'),
      $search,
      $this->t('Filter by event name…')
    );

    $build['blocklist_link'] = [
      '#type'       => 'link',
      '#title'      => $this->t('🚫 Global Blocklist'),
      '#url'        => Url::fromRoute('invitation_qr.blocklist'),
      '#attributes' => ['class' => ['button']],
    ];

    $rows = [];
    foreach ($nodes as $node) {
      $submissions = $this->qrService->getSubmissionsForNode($node->id());
      $total = count($submissions);
      $stamped = $sent = $accessReady = $accessSent = 0;
      foreach ($submissions as $sub) {
        $d = $sub->getData();
        if (!empty($d['stamped_card_fid'])) $stamped++;
        if (!empty($d['twilio_sent'])) $sent++;
        if (!empty($d['access_card_fid'])) $accessReady++;
        if (!empty($d['access_card_sent'])) $accessSent++;
      }

      // Show event type badge; nodes without field_event_type (e.g. the
      // event content type) show their content type name instead.
      $eventType = '';
      if ($node->hasField('field_event_type') && !$node->get('field_event_type')->isEmpty()) {
        $eventType = ucfirst(strtolower((string) ($node->get('field_event_type')->value ?? '')));
      }
      if ($eventType === '' && $node->type->entity) {
        $eventType = (string) $node->type->entity->label();
      }

      $rows[] = [
        ['data' => ['#type'=>'link','#title'=>$node->label(),'#url'=>Url::fromRoute('invitation_qr.submissions_list',['node'=>$node->id()])]],
        $eventType ?: '—',
        $total,
        $stamped . ' / ' . $total,
        $sent . ' / ' . $total,
        $accessReady . ' / ' . $total,
        $accessSent . ' / ' . $total,
        \Drupal::service('date.formatter')->format($node->getCreatedTime(), 'short'),
        ['data' => ['#type'=>'link','#title'=>$this->t('Manage →'),'#url'=>Url::fromRoute('invitation_qr.submissions_list',['node'=>$node->id()]),'#attributes'=>['class'=>['button','button--small']]]],
      ];
    }

    $build['table'] = [
      '#type'       => 'container',
      '#attributes' => ['class' => ['iqr-table-scroll']],
      'inner' => [
        '#type'   => 'table',
        '#header' => [
          $this->t('Event Name'),
          $this->t('Type'),
          $this->t('Guests'),
          $this->t('Inv. Stamped'),
          $this->t('Inv. Sent'),
          $this->t('Access Stamped'),
          $this->t('Access Sent'),
          $this->t('Created'),
          $this->t('Actions'),
        ],
        '#rows'   => $rows,
        '#empty'  => $search ? $this->t('No events found matching "@s".', ['@s'=>$search]) : $this->t('No invitation events found.'),
        '#attributes' => ['class' => ['iqr-events-table']],
      ],
    ];

    $currentPage = \Drupal::service('pager.parameters')->findPage();
    if ($totalCount > 0) {
      $build['table']['inner']['#caption'] = $this->t('Showing @from–@to of @total events', [
        '@from'  => $currentPage * $perPage + 1,
        '@to'    => min(($currentPage + 1) * $perPage, $totalCount),
        '@total' => $totalCount,
      ]);
    }
    // Keeps ?search= on every page link.
    $build['pager'] = ['#type' => 'pager'];

    // Always fresh: new events and new guest counts show immediately.
    $build['#cache']['max-age'] = 0;

    $build['#attached']['library'][] = 'invitation_qr/invitation-qr.admin';
    return $build;
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Global blocklist
  // ══════════════════════════════════════════════════════════════════════════

  /**
   * Global (cross-event) list of numbers that had a genuine delivery
   * failure and are now skipped on every future Twilio send. Numbers that
   * only ever hit our own sending-rate limit are never added here.
   */
  public function blocklist(Request $request): array {
    $search  = trim($request->query->get('search', ''));
    $entries = $this->qrService->getBlocklist();

    if ($search !== '') {
      $needle = strtolower($search);
      $entries = array_filter($entries, function ($entry) use ($needle) {
        $hay = strtolower(($entry['phone'] ?? '') . ' ' . ($entry['reason'] ?? '') . ' ' . ($entry['error_code'] ?? '') . ' ' . ($entry['status'] ?? ''));
        return strpos($hay, $needle) !== FALSE;
      });
    }

    $entries = array_values($entries);
    $total   = count($entries);
    $pageSize = 50;
    $pager    = \Drupal::service('pager.manager')->createPager($total, $pageSize, 0);
    $page     = $pager->getCurrentPage();
    $pageEntries = array_slice($entries, $page * $pageSize, $pageSize);

    $rows = [];
    foreach ($pageEntries as $i => $entry) {
      $serial = ($page * $pageSize) + $i + 1;
      $phone  = $entry['phone'] ?? '';
      $rows[] = [
        $serial,
        $phone ?: '—',
        $entry['reason'] ?? '—',
        $entry['error_code'] ?: '—',
        $entry['status'] ?: '—',
        $entry['fail_count'] ?? 1,
        !empty($entry['first_seen']) ? \Drupal::service('date.formatter')->format((int) $entry['first_seen'], 'short') : '—',
        !empty($entry['last_seen']) ? \Drupal::service('date.formatter')->format((int) $entry['last_seen'], 'short') : '—',
        // Checkbox for bulk unblock, rather than a per-row form — lets an
        // admin select a whole group (e.g. everyone blocked for the same
        // stale reason, or a batch export from CSV) and unblock them in one
        // submit instead of clicking "Unblock" once per number.
        ['data' => ['#type'=>'html_tag','#tag'=>'input','#attributes'=>['type'=>'checkbox','name'=>'phones[]','value'=>$phone,'class'=>['iqr-blocklist-cb']]]],
      ];
    }

    $build = [];
    $build['back'] = [
      '#type'       => 'link',
      '#title'      => $this->t('← Back to All Events'),
      '#url'        => Url::fromRoute('invitation_qr.all_events'),
      '#attributes' => ['class' => ['iqr-back-link']],
    ];

    $build['intro'] = [
      '#type'  => 'html_tag',
      '#tag'   => 'p',
      '#value' => $this->t('Numbers below failed to deliver for a real reason (invalid number, blocked, opted out, etc.) and are now skipped automatically on every future send — single, bulk, or adhoc. Numbers that only ever failed because our own sending rate limit was exceeded are never listed here; those get retried normally.'),
    ];

    $build['toolbar'] = [
      '#type'       => 'container',
      '#attributes' => ['class' => ['iqr-blocklist-toolbar'], 'style' => 'display:flex;gap:1rem;align-items:center;flex-wrap:wrap;'],
      'search' => $this->buildSearchForm(
        Url::fromRoute('invitation_qr.blocklist'),
        $search,
        $this->t('Search phone, reason, error code…')
      ),
      'export' => [
        '#type'       => 'link',
        '#title'      => $this->t('⬇ Export CSV'),
        '#url'        => Url::fromRoute('invitation_qr.blocklist_export', [], ['query' => $search !== '' ? ['search' => $search] : []]),
        '#attributes' => ['class' => ['button']],
      ],
    ];

    $pageCount = (int) ceil($total / $pageSize);

    // Bulk unblock bar — reused above and below the table so it's within
    // reach on a long (up to 50-row) page without scrolling back up.
    $bulkBar = function (string $idSuffix) {
      return [
        '#type'       => 'container',
        '#attributes' => ['class' => ['iqr-blocklist-bulk-bar'], 'style' => 'display:flex;gap:1rem;align-items:center;flex-wrap:wrap;margin:12px 0;'],
        'button' . $idSuffix => [
          '#type'       => 'html_tag',
          '#tag'        => 'button',
          '#attributes' => ['type' => 'submit', 'class' => ['button', 'button--primary']],
          '#value'      => $this->t('🔓 Unblock Selected'),
        ],
        'count' . $idSuffix => [
          '#type'       => 'html_tag',
          '#tag'        => 'span',
          '#attributes' => ['class' => ['iqr-blocklist-selected-count', 'iqr-bulk-info']],
          '#value'      => $this->t('0 selected'),
        ],
      ];
    };

    // The whole table lives inside one form so every checked "phones[]" box
    // submits together to a single bulk-unblock action — a per-row form
    // (the old approach) can't be grouped into one submit, since nested
    // <form> elements aren't valid HTML.
    $build['blocklist_form'] = [
      '#type'       => 'html_tag',
      '#tag'        => 'form',
      '#attributes' => [
        'method' => 'post',
        'action' => Url::fromRoute('invitation_qr.blocklist_bulk_remove', [], ['query' => $search !== '' ? ['search' => $search] : []])->toString(),
        'id'     => 'iqr-blocklist-bulk-form',
      ],
      'token' => [
        '#type' => 'html_tag',
        '#tag'  => 'input',
        '#attributes' => ['type' => 'hidden', 'name' => 'form_token', 'value' => \Drupal::csrfToken()->get('iqr-blocklist')],
      ],
      'bulk_bar_top' => $bulkBar('_top'),
      'table' => [
        '#type'       => 'container',
        '#attributes' => ['class' => ['iqr-table-scroll']],
        'inner' => [
          '#type'   => 'table',
          '#header' => [
            $this->t('#'),
            $this->t('Phone'),
            $this->t('Reason'),
            $this->t('Twilio Error Code'),
            $this->t('Last Status'),
            $this->t('Fail Count'),
            $this->t('First Failed'),
            $this->t('Last Failed'),
            ['data' => ['#type'=>'html_tag','#tag'=>'input','#attributes'=>['type'=>'checkbox','id'=>'iqr-blocklist-select-all','title'=>$this->t('Select all')]]],
          ],
          '#rows'   => $rows,
          '#empty'  => $this->t('No numbers are blocklisted.'),
          '#attributes' => ['class' => ['iqr-blocklist-table']],
        ],
      ],
      'bulk_bar_bottom' => $bulkBar('_bottom'),
    ];

    if ($pageCount > 1) {
      $build['page_info'] = [
        '#type'  => 'html_tag',
        '#tag'   => 'p',
        '#value' => $this->t('Page @cur of @total (@n total blocked numbers)', ['@cur' => $page + 1, '@total' => $pageCount, '@n' => $total]),
        '#attributes' => ['class' => ['iqr-page-info']],
      ];
    }

    $build['pager'] = [
      '#type'     => 'pager',
      '#element'  => 0,
      '#quantity' => 5,
    ];

    $build['#attached']['library'][] = 'invitation_qr/invitation-qr.admin';
    $build['#attached']['html_head'][] = [[
      '#type'       => 'html_tag',
      '#tag'        => 'script',
      '#attributes' => [],
      '#children'   => Markup::create("
        document.addEventListener('DOMContentLoaded', function() {
          var form      = document.getElementById('iqr-blocklist-bulk-form');
          var selectAll = document.getElementById('iqr-blocklist-select-all');
          var countEls  = document.querySelectorAll('.iqr-blocklist-selected-count');

          function getCheckboxes() {
            return document.querySelectorAll('input[name=\"phones[]\"]');
          }
          function getChecked() {
            return document.querySelectorAll('input[name=\"phones[]\"]:checked');
          }
          function updateCount() {
            var n = getChecked().length;
            countEls.forEach(function(el) {
              el.textContent = n + ' selected';
              el.classList.toggle('has-selection', n > 0);
            });
          }

          if (selectAll) {
            selectAll.addEventListener('change', function() {
              getCheckboxes().forEach(function(cb) { cb.checked = selectAll.checked; });
              updateCount();
            });
          }

          document.addEventListener('change', function(e) {
            if (e.target && e.target.name === 'phones[]') {
              updateCount();
              if (selectAll && !e.target.checked) selectAll.checked = false;
              if (selectAll) {
                var all = getCheckboxes();
                if (all.length > 0 && all.length === getChecked().length) selectAll.checked = true;
              }
            }
          });

          if (form) {
            form.addEventListener('submit', function(e) {
              var checked = getChecked();
              if (checked.length === 0) {
                e.preventDefault();
                alert('Please select at least one number first.');
                return;
              }
              if (!confirm('Unblock ' + checked.length + ' selected number(s)? They will be included in future sends again.')) {
                e.preventDefault();
              }
            });
          }
        });
      "),
    ], 'iqr_blocklist_bulk_js'];

    return $build;
  }

  public function blocklistRemove(Request $request): RedirectResponse {
    $token = $request->request->get('form_token', '');
    if (!\Drupal::csrfToken()->validate($token, 'iqr-blocklist')) {
      $this->messenger()->addError($this->t('Security token invalid — please try again.'));
      return $this->redirect('invitation_qr.blocklist');
    }

    $phone = trim($request->request->get('phone', ''));
    if ($phone) {
      $this->qrService->removeFromBlocklist($phone);
      $this->messenger()->addStatus($this->t('@phone removed from the blocklist — it will be included in future sends again.', ['@phone' => $phone]));
    }

    return $this->redirect('invitation_qr.blocklist');
  }

  /**
   * Unblocks a whole group of numbers selected via the checkboxes on the
   * Global Blocklist page in one submit — e.g. everyone who was blocked for
   * the same stale/no-longer-relevant reason, or an admin working through a
   * CSV export offline and clearing the batch at once. Same underlying
   * removeFromBlocklist() as the single-number path, just looped.
   */
  public function blocklistBulkRemove(Request $request): RedirectResponse {
    $token = $request->request->get('form_token', '');
    if (!\Drupal::csrfToken()->validate($token, 'iqr-blocklist')) {
      $this->messenger()->addError($this->t('Security token invalid — please try again.'));
      return $this->redirect('invitation_qr.blocklist');
    }

    $phones = $request->request->all('phones') ?: [];
    $phones = array_filter(array_map('trim', is_array($phones) ? $phones : []));

    if (empty($phones)) {
      $this->messenger()->addWarning($this->t('No numbers selected. Please tick the checkboxes next to the numbers you want to unblock.'));
      return $this->redirect('invitation_qr.blocklist');
    }

    foreach ($phones as $phone) {
      $this->qrService->removeFromBlocklist($phone);
    }

    $this->messenger()->addStatus($this->t(
      '@count number(s) removed from the blocklist — they will be included in future sends again.',
      ['@count' => count($phones)]
    ));

    return $this->redirect('invitation_qr.blocklist');
  }

  public function blocklistExport(Request $request): StreamedResponse {
    $search  = trim($request->query->get('search', ''));
    $entries = $this->qrService->getBlocklist();

    if ($search !== '') {
      $needle = strtolower($search);
      $entries = array_filter($entries, function ($entry) use ($needle) {
        $hay = strtolower(($entry['phone'] ?? '') . ' ' . ($entry['reason'] ?? '') . ' ' . ($entry['error_code'] ?? '') . ' ' . ($entry['status'] ?? ''));
        return strpos($hay, $needle) !== FALSE;
      });
    }

    $headers = ['Phone', 'Reason', 'Twilio Error Code', 'Last Status', 'Fail Count', 'First Failed', 'Last Failed'];
    $csvRows = [];
    foreach ($entries as $entry) {
      $csvRows[] = [
        $entry['phone']      ?? '',
        $entry['reason']     ?? '',
        $entry['error_code'] ?? '',
        $entry['status']     ?? '',
        $entry['fail_count'] ?? 1,
        !empty($entry['first_seen']) ? \Drupal::service('date.formatter')->format((int) $entry['first_seen'], 'custom', 'Y-m-d H:i') : '',
        !empty($entry['last_seen'])  ? \Drupal::service('date.formatter')->format((int) $entry['last_seen'],  'custom', 'Y-m-d H:i') : '',
      ];
    }

    $response = new StreamedResponse(function () use ($headers, $csvRows) {
      $handle = fopen('php://output', 'w');
      fwrite($handle, "\xEF\xBB\xBF");
      fputcsv($handle, $headers);
      foreach ($csvRows as $row) {
        fputcsv($handle, $row);
      }
      fclose($handle);
    });

    $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
    $response->headers->set('Content-Disposition', 'attachment; filename="invitation-qr-blocklist.csv"');
    $response->headers->set('Cache-Control', 'no-cache, no-store, must-revalidate');

    return $response;
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Per-event submissions list
  // ══════════════════════════════════════════════════════════════════════════

  public function list(NodeInterface $node, Request $request): array {
    $config      = $this->config('invitation_qr.settings');
    $submissions = $this->qrService->getSubmissionsForNode($node->id());
    $search      = trim($request->query->get('search', ''));

    $invCardField      = $config->get('invitation_card_field') ?: 'field_invitation_card';
    $nodeHasInvCardImg = $node->hasField($invCardField) && !$node->get($invCardField)->isEmpty();

    $accessCardField      = $config->get('access_card_field') ?: 'field_access_card';
    $nodeHasAccessCardImg = $node->hasField($accessCardField) && !$node->get($accessCardField)->isEmpty();

    $total = count($submissions);
    $stamped = $unstamped = $unsent = $accessReady = $accessUnsent = $accessUnstamped = 0;
    // Invitation stamping and access-card stamping are tracked (and
    // actioned) completely independently, not as one combined bucket:
    // invitation stamping is conditional — it only ever applies when
    // name_enabled is on AND the guest has a name to overlay, so plenty of
    // guests will never need it at all. Access-card stamping isn't
    // conditional in that sense — every guest on a node that has an access
    // card image is meant to get their own uniquely-QR-stamped card for
    // check-in, so its backlog is a different kind of thing and deserves
    // its own count/button ("Process Unstamped Access Cards" below) rather
    // than being folded into invitation status.
    foreach ($submissions as $sub) {
      $d = $sub->getData();
      if (!empty($d['stamped_card_fid'])) {
        $stamped++;
      }
      elseif ($this->invitationOverlayApplies($d, $nodeHasInvCardImg, $config)) {
        // Genuinely still needs a name-overlay stamp and doesn't have one.
        $unstamped++;
      }
      // else: this guest's invitation never needs (and will never get) a
      // stamped image — not counted in either bucket, since there's
      // nothing pending for them.

      // Sending is independent of stamping — a guest can be fully sent via
      // the Twilio Content Template without ever having a stamped_card_fid,
      // so this must NOT be gated on the stamped branch above.
      if (empty($d['twilio_sent'])) {
        $unsent++;
      }

      if (!empty($d['access_card_fid'])) {
        $accessReady++;
        if (empty($d['access_card_sent'])) $accessUnsent++;
      }
      elseif ($nodeHasAccessCardImg) {
        $accessUnstamped++;
      }
    }

    // Get checkin count with a single DB query — much faster than per-row isCheckedIn().
    // Same guest set as the list (this node's own webform).
    $sids = array_map('intval', array_keys($submissions));

    $checkedIn = 0;
    if (!empty($sids)) {
      $checkedIn = (int) \Drupal::database()->select('webform_submission_data', 'w')
        ->condition('w.sid', $sids, 'IN')
        ->condition('w.name', 'checkin')
        ->condition('w.value', 'yes')
        ->condition('w.property', '')
        ->condition('w.delta', 0)
        ->countQuery()
        ->execute()
        ->fetchField();
    }

    // Download-only events behave as if Twilio were off on this page: no
    // send buttons, send/status columns, bulk bar or ad-hoc form.
    $downloadOnly  = $this->qrService->isDownloadOnly((int) $node->id());
    $twilioEnabled = (bool) $config->get('twilio_enabled') && !$downloadOnly;
    $build = [];

    // Back link.
    $build['back'] = ['#type'=>'link','#title'=>$this->t('← All Events'),'#url'=>Url::fromRoute('invitation_qr.all_events'),'#attributes'=>['class'=>['iqr-back-link']]];

    // Event meta (type, date, venue, time).
    $build['event_meta'] = $this->buildEventMeta($node);

    if ($downloadOnly) {
      $build['download_only_notice'] = [
        '#type'       => 'html_tag',
        '#tag'        => 'div',
        '#attributes' => ['class' => ['messages', 'messages--status', 'iqr-download-only']],
        '#value'      => $this->t('⬇ <strong>Download-only event</strong> — nothing is sent to WhatsApp. Stamp the access cards, then use “Download Access Card ZIP”.'),
      ];
    }

    // Stats bar.
    $build['stats'] = [
      '#type' => 'html_tag', '#tag' => 'div', '#attributes' => ['class' => ['iqr-stats-bar']],
      'total'         => $this->statChip($this->t('Total Guests'),        $total,        'gray'),
      'stamped'       => $this->statChip($this->t('Inv. Stamped'),        $stamped,      'green'),
      'unstamped'     => $this->statChip($this->t('Not Stamped'),         $unstamped,    'orange'),
      'unsent'        => $downloadOnly ? [] : $this->statChip($this->t('Inv. Unsent'), $unsent, 'blue'),
      'accessReady'   => $this->statChip($this->t('Access Stamped'),      $accessReady,  'green'),
      'accessUnstamped' => $this->statChip($this->t('Access Not Stamped'), $accessUnstamped, 'orange'),
      'accessUnsent'  => $downloadOnly ? [] : $this->statChip($this->t('Access Unsent'), $accessUnsent, 'purple'),
      'checkedIn'     => $this->statChip($this->t('Checked In'),          $checkedIn,    'teal'),
      'notCheckedIn'  => $this->statChip($this->t('Not Checked In'),      $total - $checkedIn, 'orange'),
      // Virtual participants are never stamped/listed — just counted.
      'virtual'       => ($virtualCount = $this->qrService->countVirtualForNode((int) $node->id())) > 0
        ? $this->statChip($this->t('Virtual (excluded)'), $virtualCount, 'gray')
        : [],
    ];

    // Top action toolbar.
    // canAdminister = full access (administer invitation qr)
    // canAccess     = limited access (access invitation qr submissions / view guest pii)
    $canAdminister = \Drupal::currentUser()->hasPermission('administer invitation qr')
      || \Drupal::currentUser()->hasPermission('administer site configuration');

    // Check-in staff can see PII but not bulk actions.
    $canCheckin = \Drupal::currentUser()->hasPermission('checkin guests') || $canAdminister;

    $build['actions'] = ['#type' => 'container', '#attributes' => ['class' => ['iqr-actions']]];

    // Admin only buttons.
    if ($canAdminister) {
      if ($unstamped > 0) {
        $build['actions']['process'] = ['#type'=>'link','#title'=>$this->t('⚙ Process @n Unstamped Invitations',['@n'=>$unstamped]),'#url'=>Url::fromRoute('invitation_qr.process_unstamped',['node'=>$node->id()]),'#attributes'=>['class'=>['button','button--primary']]];
      }
      if ($accessUnstamped > 0) {
        // Separate action/route from invitation stamping above — see the
        // comment on $accessUnstamped's computation for why these are kept
        // independent rather than combined into one button/count.
        $build['actions']['process_access'] = ['#type'=>'link','#title'=>$this->t('⚙ Process @n Unstamped Access Cards',['@n'=>$accessUnstamped]),'#url'=>Url::fromRoute('invitation_qr.process_unstamped_access',['node'=>$node->id()]),'#attributes'=>['class'=>['button','button--primary']]];
      }
      $build['actions']['regen'] = ['#type'=>'link','#title'=>$this->t('🔄 Re-Generate All Invitations'),'#url'=>Url::fromRoute('invitation_qr.generate_all',['node'=>$node->id()]),'#attributes'=>['class'=>['button']]];
      if ($twilioEnabled && $unsent > 0) {
        $build['actions']['send_all'] = ['#type'=>'link','#title'=>$this->t('📲 Send @n Unsent Invitations',['@n'=>$unsent]),'#url'=>Url::fromRoute('invitation_qr.send_all_twilio',['node'=>$node->id()]),'#attributes'=>['class'=>['button','button--primary']]];
      }
      $build['actions']['zip'] = ['#type'=>'link','#title'=>$this->t('⬇ Download Invitation ZIP'),'#url'=>Url::fromRoute('invitation_qr.download_zip',['node'=>$node->id()]),'#attributes'=>['class'=>['button']]];
      $build['actions']['access_zip'] = ['#type'=>'link','#title'=>$this->t('⬇ Download Access Card ZIP'),'#url'=>Url::fromRoute('invitation_qr.download_access_zip',['node'=>$node->id()]),'#attributes'=>['class'=>['button']]];
      if ($twilioEnabled && $accessUnsent > 0) {
        $build['actions']['send_all_access'] = [
          '#type'       => 'link',
          '#title'      => $this->t('🎟 Send @n Unsent Access Cards', ['@n' => $accessUnsent]),
          '#url'        => Url::fromRoute('invitation_qr.send_all_access_cards', ['node' => $node->id()]),
          '#attributes' => ['class' => ['button', 'button--primary', 'button--access']],
        ];
      }
      $build['actions']['restamp_access'] = [
        '#type'       => 'link',
        '#title'      => $this->t('🔁 Re-stamp Access Cards'),
        '#url'        => Url::fromRoute('invitation_qr.restamp_access_cards', ['node' => $node->id()]),
        '#attributes' => ['class' => ['button', 'button--warning']],
      ];
      if ($twilioEnabled) {
        $build['adhoc'] = $this->buildAdhocForm($node);
      }
      $build['actions']['event_settings'] = [
        '#type'       => 'link',
        '#title'      => $this->t('🎛 Event Card Settings'),
        '#url'        => Url::fromRoute('invitation_qr.event_card_settings', ['node' => $node->id()]),
        '#attributes' => ['class' => ['button'], 'title' => $this->t('Download-only mode and name on access card')],
      ];
    }

    // Buttons visible to all roles with access.
    $unreadReplies = $this->countUnreadReplies($submissions, $node->id());
    $build['actions']['rsvp'] = [
      '#type'       => 'link',
      '#title'      => $unreadReplies > 0
        ? $this->t('📊 RSVP Dashboard 🔴 @n new', ['@n' => $unreadReplies])
        : $this->t('📊 RSVP Dashboard'),
      '#url'        => Url::fromRoute('invitation_qr.rsvp_dashboard', ['node' => $node->id()]),
      '#attributes' => ['class' => ['button']],
    ];

    // ── Filters ───────────────────────────────────────────────────────────────
    $filterInvSent    = (string) ($request->query->get('inv_sent') ?? '');
    $filterInvStatus  = (string) ($request->query->get('inv_status') ?? '');
    $filterAccSent    = (string) ($request->query->get('acc_sent') ?? '');
    $filterAccStatus  = (string) ($request->query->get('acc_status') ?? '');
    $filterRsvp       = (string) ($request->query->get('rsvp_filter') ?? '');
    $filterCheckin    = (string) ($request->query->get('checkin_filter') ?? '');
    $sortOrder        = (string) ($request->query->get('sort_order') ?? 'desc');
    $perPageParam     = (string) ($request->query->get('per_page') ?? '100');

    // Guest search.
    $build['search_form'] = $this->buildSearchForm(
      Url::fromRoute('invitation_qr.submissions_list', ['node' => $node->id()]),
      $search,
      $this->t('Filter by name, phone or email…')
    );

    // Filter dropdowns.
    $filterUrl = Url::fromRoute('invitation_qr.submissions_list', ['node' => $node->id()])->toString();
    $build['filters'] = [
      '#type'   => 'html_tag',
      '#tag'    => 'form',
      '#attributes' => [
        'method' => 'get',
        'action' => $filterUrl,
        'class'  => ['iqr-filters'],
      ],
      // Preserve search query.
      'search_hidden' => [
        '#type'       => 'html_tag',
        '#tag'        => 'input',
        '#attributes' => ['type' => 'hidden', 'name' => 'search', 'value' => $search],
      ],
      'inv_sent' => $this->buildFilterSelect('inv_sent', $this->t('Inv. Sent'), [
        ''       => $this->t('— All —'),
        'yes'    => $this->t('✅ Sent'),
        'failed' => $this->t('❌ Failed'),
        'unsent' => $this->t('⏳ Unsent'),
      ], $filterInvSent),
      'inv_status' => $this->buildFilterSelect('inv_status', $this->t('Inv. Status'), [
        ''            => $this->t('— All —'),
        'delivered'   => $this->t('✅ Delivered'),
        'read'        => $this->t('👁 Read'),
        'sent'        => $this->t('📤 Sent'),
        'undelivered' => $this->t('⚠️ Undelivered'),
        'failed'      => $this->t('❌ Failed'),
        'none'        => $this->t('— No status —'),
      ], $filterInvStatus),
      'acc_sent' => $this->buildFilterSelect('acc_sent', $this->t('Access Sent'), [
        ''       => $this->t('— All —'),
        'yes'    => $this->t('✅ Sent'),
        'failed' => $this->t('❌ Failed'),
        'unsent' => $this->t('⏳ Unsent'),
      ], $filterAccSent),
      'acc_status' => $this->buildFilterSelect('acc_status', $this->t('Access Status'), [
        ''            => $this->t('— All —'),
        'delivered'   => $this->t('✅ Delivered'),
        'read'        => $this->t('👁 Read'),
        'sent'        => $this->t('📤 Sent'),
        'undelivered' => $this->t('⚠️ Undelivered'),
        'failed'      => $this->t('❌ Failed'),
        'none'        => $this->t('— No status —'),
      ], $filterAccStatus),
      'rsvp_filter' => $this->buildFilterSelect('rsvp_filter', $this->t('RSVP'), [
        ''        => $this->t('— All —'),
        'yes'     => $this->t('✅ Coming'),
        'no'      => $this->t('❌ Declined'),
        'pending' => $this->t('⏳ No reply'),
      ], $filterRsvp),
      'checkin_filter' => $this->buildFilterSelect('checkin_filter', $this->t('Checked In'), [
        ''    => $this->t('— All —'),
        'yes' => $this->t('✅ Checked In'),
        'no'  => $this->t('❌ Not Checked In'),
      ], $filterCheckin),
      'sort_order' => $this->buildFilterSelect('sort_order', $this->t('Sort by Date'), [
        'desc' => $this->t('⬇ Newest first'),
        'asc'  => $this->t('⬆ Oldest first'),
      ], $sortOrder),
      'per_page' => $this->buildFilterSelect('per_page', $this->t('Per page'), [
        '25'  => '25',
        '50'  => '50',
        '100' => '100',
        '250' => '250',
        '500' => '500',
        'all' => $this->t('All'),
      ], $perPageParam),
      'submit' => [
        '#type'       => 'html_tag',
        '#tag'        => 'button',
        '#attributes' => ['type' => 'submit', 'class' => ['button']],
        '#value'      => $this->t('Filter'),
      ],
      'clear' => [
        '#type'       => 'html_tag',
        '#tag'        => 'a',
        '#attributes' => ['href' => $filterUrl, 'class' => ['button']],
        '#value'      => $this->t('Clear'),
      ],
      'csv' => [
        '#type'       => 'html_tag',
        '#tag'        => 'a',
        '#attributes' => [
          'href'  => Url::fromRoute('invitation_qr.download_csv', ['node' => $node->id()], [
            'query' => array_filter([
              'search'         => $search,
              'inv_sent'       => $filterInvSent,
              'inv_status'     => $filterInvStatus,
              'acc_sent'       => $filterAccSent,
              'acc_status'     => $filterAccStatus,
              'rsvp_filter'    => $filterRsvp,
              'checkin_filter' => $filterCheckin,
              'sort_order'     => $sortOrder,
            ]),
          ])->toString(),
          'class' => ['button', 'button--primary'],
          'title' => $this->t('Download current filter results as CSV'),
        ],
        '#value' => $this->t('⬇ Download CSV'),
      ],
    ];

    // Bulk send form wrapping the table.
    $bulkActionUrl = Url::fromRoute('invitation_qr.send_bulk_twilio', ['node' => $node->id()]);
    $token         = \Drupal::csrfToken()->get('invitation_qr_bulk_' . $node->id());
    $tokenField    = '<input type="hidden" name="iqr_bulk_token" value="' . htmlspecialchars($token) . '">';

    // ── Pagination ────────────────────────────────────────────────────────────
    $showAll  = ($perPageParam === 'all');
    $perPageOptions = ['25', '50', '100', '250', '500', 'all'];
    if (!in_array($perPageParam, $perPageOptions)) {
      $perPage = 100;
      $perPageParam = '100';
      $showAll = FALSE;
    }
    else {
      $perPage = $showAll ? 99999 : (int) $perPageParam;
    }
    $currentPage = max(0, (int) ($request->query->get('page') ?? 0));

    // Sort submissions by created date.
    $submissionsArray = iterator_to_array($submissions);
    usort($submissionsArray, function ($a, $b) use ($sortOrder) {
      return $sortOrder === 'asc'
        ? $a->getCreatedTime() <=> $b->getCreatedTime()
        : $b->getCreatedTime() <=> $a->getCreatedTime();
    });
    $submissions = $submissionsArray;

    $rows        = [];
    $allRows     = []; // collect all filtered rows first for accurate count
    $serialStart = ($currentPage * $perPage) + 1;
    $serialNum   = $serialStart;

    foreach ($submissions as $submission) {
      $data            = $submission->getData();
      $hasInvFid       = !empty($data['stamped_card_fid']);
      $hasAccessFid    = !empty($data['access_card_fid']);
      $isSent          = !empty($data['twilio_sent']);
      $isAccessSent    = !empty($data['access_card_sent']);
      $checkedIn       = $this->qrService->isCheckedIn($submission);
      $rsvp            = $data['rsvp'] ?? '';
      $rsvpBadge       = match($rsvp) {
        'yes'   => '<span class="iqr-rsvp-yes">✅ Coming</span>',
        'no'    => '<span class="iqr-rsvp-no">❌ Declined</span>',
        default => '<span class="iqr-pending">⏳ No reply</span>',
      };

      if ($search) {
        $hay = strtolower((\Drupal\invitation_qr\Service\InvitationQrService::guestName($data)).' '.($data['phone_number']??'').' '.($data['email']??''));
        if (strpos($hay, strtolower($search)) === FALSE) continue;
      }

      // ── Apply dropdown filters ──────────────────────────────────────────────
      $invState    = $this->qrService->getInvSendState((int) $submission->id());
      $accessState = $this->qrService->getAccessSendState((int) $submission->id());

      $invDeliveryRaw    = \Drupal::database()->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $submission->id())
        ->condition('name', 'inv_delivery_status')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField() ?: '';

      $accessDeliveryRaw = \Drupal::database()->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $submission->id())
        ->condition('name', 'access_delivery_status')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField() ?: '';

      if ($filterInvSent !== '') {
        if ($filterInvSent === 'unsent' && $invState !== 'unsent') continue;
        if ($filterInvSent === 'yes'    && $invState !== 'sent')   continue;
        if ($filterInvSent === 'failed' && $invState !== 'failed') continue;
      }
      if ($filterInvStatus !== '') {
        if ($filterInvStatus === 'none' && $invDeliveryRaw !== '') continue;
        if ($filterInvStatus !== 'none' && $invDeliveryRaw !== $filterInvStatus) continue;
      }
      if ($filterAccSent !== '') {
        if ($filterAccSent === 'unsent' && $accessState !== 'unsent') continue;
        if ($filterAccSent === 'yes'    && $accessState !== 'sent')   continue;
        if ($filterAccSent === 'failed' && $accessState !== 'failed') continue;
      }
      if ($filterAccStatus !== '') {
        if ($filterAccStatus === 'none' && $accessDeliveryRaw !== '') continue;
        if ($filterAccStatus !== 'none' && $accessDeliveryRaw !== $filterAccStatus) continue;
      }
      if ($filterRsvp !== '') {
        if ($filterRsvp === 'pending' && !empty($rsvp)) continue;
        if ($filterRsvp !== 'pending' && $rsvp !== $filterRsvp) continue;
      }

      // Filter: Checked In — must be in first loop so $filteredTotal is correct.
      if ($filterCheckin !== '') {
        $isCheckedInCheck = $this->qrService->isCheckedIn($submission);
        if ($filterCheckin === 'yes' && !$isCheckedInCheck) continue;
        if ($filterCheckin === 'no'  &&  $isCheckedInCheck) continue;
      }

      // Collect all filtered sids for total count.
      $allRows[] = $submission->id();
    }

    // Total filtered count for pagination.
    $filteredTotal = count($allRows);
    $totalPages    = (int) ceil($filteredTotal / $perPage);
    $currentPage   = min($currentPage, max(0, $totalPages - 1));
    $pageSlice     = array_slice($allRows, $currentPage * $perPage, $perPage);
    $pageSliceSet  = array_flip($pageSlice);
    $serialNum     = ($currentPage * $perPage) + 1;

    // Now build rows only for current page submissions.
    foreach ($submissions as $submission) {
      if (!isset($pageSliceSet[$submission->id()])) continue;

      $data         = $submission->getData();
      $hasInvFid    = !empty($data['stamped_card_fid']);
      $hasAccessFid = !empty($data['access_card_fid']);
      // Bare QR fallback — saved for every submission regardless of whether
      // either card image exists. Lets access-card sending/downloading work
      // for nodes with no access_card design (older submissions from before
      // this field existed simply won't have it, which is fine — they fall
      // back to the "not ready" state below same as before).
      $hasQrFid     = !empty($data['qr_fid']);
      $checkedIn    = $this->qrService->isCheckedIn($submission);
      $rsvp         = $data['rsvp'] ?? '';
      $rsvpBadge    = match($rsvp) {
        'yes'   => '<span class="iqr-rsvp-yes">✅ Coming</span>',
        'no'    => '<span class="iqr-rsvp-no">❌ Declined</span>',
        default => '<span class="iqr-pending">⏳ No reply</span>',
      };

      $invState    = $this->qrService->getInvSendState((int) $submission->id());
      $accessState = $this->qrService->getAccessSendState((int) $submission->id());

      $invDeliveryRaw    = \Drupal::database()->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $submission->id())
        ->condition('name', 'inv_delivery_status')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField() ?: '';

      $accessDeliveryRaw = \Drupal::database()->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $submission->id())
        ->condition('name', 'access_delivery_status')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField() ?: '';

      // Filter: Inv. Sent
      if ($filterInvSent !== '') {
        if ($filterInvSent === 'unsent' && $invState !== 'unsent') continue;
        if ($filterInvSent === 'yes' && $invState !== 'sent') continue;
        if ($filterInvSent === 'failed' && $invState !== 'failed') continue;
      }

      // Filter: Inv. Status
      if ($filterInvStatus !== '') {
        if ($filterInvStatus === 'none' && $invDeliveryRaw !== '') continue;
        if ($filterInvStatus !== 'none' && $invDeliveryRaw !== $filterInvStatus) continue;
      }

      // Filter: Access Sent
      if ($filterAccSent !== '') {
        if ($filterAccSent === 'unsent' && $accessState !== 'unsent') continue;
        if ($filterAccSent === 'yes' && $accessState !== 'sent') continue;
        if ($filterAccSent === 'failed' && $accessState !== 'failed') continue;
      }

      // Filter: Access Status
      if ($filterAccStatus !== '') {
        if ($filterAccStatus === 'none' && $accessDeliveryRaw !== '') continue;
        if ($filterAccStatus !== 'none' && $accessDeliveryRaw !== $filterAccStatus) continue;
      }

      // Filter: RSVP
      if ($filterRsvp !== '') {
        if ($filterRsvp === 'pending' && !empty($rsvp)) continue;
        if ($filterRsvp !== 'pending' && $rsvp !== $filterRsvp) continue;
      }

      // Filter: Checked In
      if ($filterCheckin !== '') {
        $isCheckedIn = $this->qrService->isCheckedIn($submission);
        if ($filterCheckin === 'yes' && !$isCheckedIn) continue;
        if ($filterCheckin === 'no'  &&  $isCheckedIn) continue;
      }

      // Checkbox for bulk select. Bulk-send (invitation or RSVP reminder)
      // no longer requires a stamped card image, so selection is available
      // for every guest, not just ones with a stamped_card_fid.
      $checkCell = ['data' => ['#type'=>'html_tag','#tag'=>'input','#attributes'=>['type'=>'checkbox','name'=>'sids[]','value'=>$submission->id(),'class'=>['iqr-select-cb']]]];

      // Invitation card download — only meaningful if a card was actually
      // stamped/uploaded; nodes with no invitation_card field have nothing
      // to download here (the guest still received the invitation via the
      // Twilio template itself).
      $invDownloadCell = $hasInvFid
        ? ['data' => ['#type'=>'link','#title'=>$this->t('⬇ Inv.'),'#url'=>Url::fromRoute('invitation_qr.download_single',['submission'=>$submission->id()]),'#attributes'=>['class'=>['button','button--small']]]]
        : ['data' => ['#markup' => '<span class="iqr-pending">⏳</span>']];

      // Access card download — falls back to the bare QR code when there's
      // no access_card image to stamp it onto.
      $accessDownloadCell = ($hasAccessFid || $hasQrFid)
        ? ['data' => ['#type'=>'link','#title'=>$this->t('⬇ Access'),'#url'=>Url::fromRoute('invitation_qr.download_access_single',['submission'=>$submission->id()]),'#attributes'=>['class'=>['button','button--small']]]]
        : ['data' => ['#markup' => '<span class="iqr-pending">⏳</span>']];

      // ── Three-state send cells ────────────────────────────────────────────
      // States: unsent → sending (queued, button disabled) → sent
      // Idempotent: clicking again while 'sending' does nothing.

      // Invitation send cell — visible to all with access. No longer
      // requires a stamped card image: a node with no invitation_card field
      // sends via its resolved Twilio Content Template (own approved image,
      // or text-only) plus the guest-name variable.
      $invSendCell = ['data' => ['#markup' => '—']];
      if ($twilioEnabled) {
        if ($invState === 'sent') {
          $invSendCell = ['data' => ['#type' => 'link',
            '#title'      => $this->t('🔁 Resend Inv.'),
            '#url'        => Url::fromRoute('invitation_qr.send_single_twilio', ['submission' => $submission->id()], ['query' => ['resend' => '1']]),
            '#attributes' => ['class' => ['button', 'button--small', 'button--resend'],
                              'title' => $this->t('Invitation already sent. Click to resend.')],
          ]];
        }
        elseif ($invState === 'sending') {
          // In progress — disabled, no link.
          $invSendCell = ['data' => ['#markup' => '<span class="iqr-sending button button--small button--disabled" title="Queued for sending…">⏳ Sending…</span>']];
        }
        else {
          // unsent — active send button.
          $invSendCell = ['data' => ['#type' => 'link',
            '#title'      => $this->t('📩 Send Inv.'),
            '#url'        => Url::fromRoute('invitation_qr.send_single_twilio', ['submission' => $submission->id()]),
            '#attributes' => ['class' => ['button', 'button--small', 'button--primary'],
                              'title' => $this->t('Send invitation card (1–2 months before event).')],
          ]];
        }
      }

      // Access card send cell — visible to all with access. Falls back to
      // the bare QR code (qr_fid) when there's no access_card image — a
      // node with no access-card design still needs guests to receive a
      // scannable QR, it just won't have a branded background.
      $accessSendCell = ['data' => ['#markup' => '—']];
      if ($twilioEnabled && ($hasAccessFid || $hasQrFid)) {
        // Guest declined — never show send button.
        if (($data['rsvp'] ?? '') === 'no') {
          $accessSendCell = ['data' => ['#markup' => '<span class="iqr-declined" title="Guest declined RSVP — access card blocked.">❌ Declined</span>']];
        }
        // Invitation never sent — block access card send.
        elseif ($invState === 'unsent') {
          $accessSendCell = ['data' => ['#markup' => '<span class="iqr-pending" title="Send invitation first before sending access card.">⏸ Send Inv. First</span>']];
        }
        elseif ($accessState === 'sent') {
          $accessSendCell = ['data' => ['#type' => 'link',
            '#title'      => $this->t('🔁 Resend Access'),
            '#url'        => Url::fromRoute('invitation_qr.send_single_access_card', ['submission' => $submission->id()], ['query' => ['resend' => '1']]),
            '#attributes' => ['class' => ['button', 'button--small', 'button--resend'],
                              'title' => $this->t('Access card already sent. Click to resend.')],
          ]];
        }
        elseif ($accessState === 'sending') {
          $accessSendCell = ['data' => ['#markup' => '<span class="iqr-sending button button--small button--disabled" title="Queued for sending…">⏳ Sending…</span>']];
        }
        else {
          $accessSendCell = ['data' => ['#type' => 'link',
            '#title'      => $this->t('🎟 Send Access'),
            '#url'        => Url::fromRoute('invitation_qr.send_single_access_card', ['submission' => $submission->id()]),
            '#attributes' => ['class' => ['button', 'button--small', 'button--access'],
                              'title' => $this->t('Send access card (7 days before event).')],
          ]];
        }
      }
      elseif ($twilioEnabled && !$hasAccessFid && !$hasQrFid) {
        $accessSendCell = ['data' => ['#markup' => '<span class="iqr-pending">Not ready</span>']];
      }

      // Status badges reflecting three states.
      $invSentBadge = match($invState) {
        'sent'    => '<span class="iqr-sent">✅ Sent</span>',
        'sending' => '<span class="iqr-sending">⏳ Sending</span>',
        'failed'  => '<span class="iqr-failed">❌ Failed</span>',
        default   => '<span class="iqr-pending">Unsent</span>',
      };
      $accessSentBadge = match($accessState) {
        'sent'    => '<span class="iqr-sent">✅ Sent</span>',
        'sending' => '<span class="iqr-sending">⏳ Sending</span>',
        'failed'  => '<span class="iqr-failed">❌ Failed</span>',
        default   => '<span class="iqr-pending">Unsent</span>',
      };

      // Delivery status from Twilio status callback.
      $invDeliveryBadge    = $this->deliveryStatusBadge($invDeliveryRaw);
      $accessDeliveryBadge = $this->deliveryStatusBadge($accessDeliveryRaw);

      $row = [
        ['data' => ['#markup' => '<span class="iqr-serial">' . $serialNum++ . '</span>']],
        $checkCell,
        (\Drupal\invitation_qr\Service\InvitationQrService::guestName($data) ?: '—'),
        $data['phone_number'] ?? '—',
        $data['email']        ?? '—',
        $data['guest_token']  ?? '—',
        // Invitation card status.
        $hasInvFid
          ? ['data' => ['#markup' => '<span class="iqr-ready">✅ Ready</span>']]
          : ['data' => ['#markup' => '<span class="iqr-pending">⏳ Queued</span>']],
        // Access card status.
        $hasAccessFid
          ? ['data' => ['#markup' => '<span class="iqr-ready">✅ Ready</span>']]
          : ['data' => ['#markup' => '<span class="iqr-pending">⏳ Queued</span>']],
        // Check-in.
        $checkedIn
          ? ['data' => ['#markup' => '<span class="iqr-ready">✅ In</span>']]
          : ['data' => ['#markup' => '<span class="iqr-pending">—</span>']],
        ['data' => ['#markup' => $rsvpBadge]],
        $invDownloadCell,
        $accessDownloadCell,
      ];

      if ($twilioEnabled) {
        $row[] = ['data' => ['#markup' => $invSentBadge]];
        $row[] = ['data' => ['#markup' => $invDeliveryBadge]];
        $row[] = $invSendCell;
        $row[] = ['data' => ['#markup' => $accessSentBadge]];
        $row[] = ['data' => ['#markup' => $accessDeliveryBadge]];
        $row[] = $accessSendCell;
      }

      $row[] = \Drupal::service('date.formatter')->format($submission->getCreatedTime(), 'short');

      // Edit button — links to webform submission edit page.
      $row[] = ['data' => ['#type' => 'link',
        '#title'      => $this->t('✏️ Edit'),
        '#url'        => Url::fromRoute('entity.webform_submission.edit_form', [
          'webform'            => 'invitation_webform',
          'webform_submission' => $submission->id(),
        ]),
        '#attributes' => ['class' => ['button', 'button--small']],
      ]];

      // Delete button — links to webform submission delete page.
      // Only show to admins — deleting is irreversible.
      if ($canAdminister) {
        $row[] = ['data' => ['#type' => 'link',
          '#title'      => $this->t('🗑 Delete'),
          '#url'        => Url::fromRoute('entity.webform_submission.delete_form', [
            'webform'            => 'invitation_webform',
            'webform_submission' => $submission->id(),
          ]),
          '#attributes' => [
            'class' => ['button', 'button--small', 'button--danger'],
            'onclick' => "return confirm('Delete submission for " . addslashes((\Drupal\invitation_qr\Service\InvitationQrService::guestName($data) ?: 'this guest')) . "? This cannot be undone.');",
          ],
        ]];
      }
      else {
        $row[] = ['data' => ['#markup' => '—']];
      }

      $rows[] = $row;
    }

    $headers = [
      '#',
      ['data' => ['#type'=>'html_tag','#tag'=>'input','#attributes'=>['type'=>'checkbox','id'=>'iqr-select-all','title'=>$this->t('Select all')]]],
      $this->t('Name'),
      $this->t('Phone'),
      $this->t('Email'),
      $this->t('Token'),
      $this->t('Inv. Card'),
      $this->t('Access Card'),
      $this->t('Check-In'),
      $this->t('RSVP'),
      $this->t('⬇ Inv.'),
      $this->t('⬇ Access'),
    ];
    if ($twilioEnabled) {
      $headers[] = $this->t('Inv. Sent');
      $headers[] = $this->t('Inv. Status');
      $headers[] = $this->t('📩 Send Inv.');
      $headers[] = $this->t('Access Sent');
      $headers[] = $this->t('Access Status');
      $headers[] = $this->t('🎟 Send Access');
    }
    $headers[] = $this->t('Submitted');
    $headers[] = $this->t('✏️ Edit');
    $headers[] = $this->t('🗑 Delete');

    $build['table'] = [
      '#type'       => 'container',
      '#attributes' => ['class' => ['iqr-table-scroll']],
      'inner' => [
        '#type'       => 'table',
        '#caption'    => $this->t('"@title" — showing @from–@to of @filtered guests (total: @total)', [
          '@title'    => $node->label(),
          '@from'     => $filteredTotal ? ($currentPage * $perPage) + 1 : 0,
          '@to'       => min(($currentPage + 1) * $perPage, $filteredTotal),
          '@filtered' => $filteredTotal,
          '@total'    => $total,
        ]),
        '#header'     => $headers,
        '#rows'       => $rows,
        '#empty'      => $this->t('No guests found.'),
        '#attributes' => ['class' => ['iqr-submissions-table']],
      ],
    ];

    // ── Pagination links ───────────────────────────────────────────────────
    if ($showAll) {
      $build['pager'] = [
        '#markup' => Markup::create(
          '<div class="iqr-pager"><span class="iqr-pager-info">Showing all ' . $filteredTotal . ' guests</span></div>'
        ),
      ];
    }
    elseif ($totalPages > 1) {
      $pagerItems = [];
      $queryBase  = array_filter([
        'search'         => $search,
        'inv_sent'       => $filterInvSent,
        'inv_status'     => $filterInvStatus,
        'acc_sent'       => $filterAccSent,
        'acc_status'     => $filterAccStatus,
        'rsvp_filter'    => $filterRsvp,
        'checkin_filter' => $filterCheckin,
        'sort_order'     => $sortOrder !== 'desc' ? $sortOrder : '',
        'per_page'       => $perPageParam !== '100' ? $perPageParam : '',
      ]);

      $pageUrl = function(int $p) use ($node, $queryBase): string {
        return Url::fromRoute('invitation_qr.submissions_list', ['node' => $node->id()], [
          'query' => $queryBase + ['page' => $p],
        ])->toString();
      };

      // First — only show when NOT on page 1.
      if ($currentPage > 0) {
        $pagerItems[] = ['#markup' => '<a href="' . $pageUrl(0) . '" class="button button--small" title="First page">« First</a>'];
      }

      // Previous — only show when NOT on page 1.
      if ($currentPage > 0) {
        $pagerItems[] = ['#markup' => '<a href="' . $pageUrl($currentPage - 1) . '" class="button button--small">‹ Prev</a>'];
      }

      // 9 page numbers centred around current page.
      $numLinks = 9;
      $half     = (int) floor($numLinks / 2);
      $start    = max(0, $currentPage - $half);
      $end      = min($totalPages - 1, $start + $numLinks - 1);
      // Adjust start if we are near the end.
      if ($end - $start < $numLinks - 1) {
        $start = max(0, $end - $numLinks + 1);
      }

      for ($p = $start; $p <= $end; $p++) {
        $label = (string) ($p + 1);
        if ($p === $currentPage) {
          $pagerItems[] = ['#markup' => '<span class="button button--small button--primary iqr-pager-current">' . $label . '</span>'];
        }
        else {
          $pagerItems[] = ['#markup' => '<a href="' . $pageUrl($p) . '" class="button button--small">' . $label . '</a>'];
        }
      }

      // Next — only show when NOT on last page.
      if ($currentPage < $totalPages - 1) {
        $pagerItems[] = ['#markup' => '<a href="' . $pageUrl($currentPage + 1) . '" class="button button--small">Next ›</a>'];
      }

      // Last — only show when NOT on last page.
      if ($currentPage < $totalPages - 1) {
        $pagerItems[] = ['#markup' => '<a href="' . $pageUrl($totalPages - 1) . '" class="button button--small" title="Last page">Last »</a>'];
      }

      $build['pager'] = [
        '#type'       => 'container',
        '#attributes' => ['class' => ['iqr-pager']],
        'info'  => ['#markup' => '<span class="iqr-pager-info">Page ' . ($currentPage + 1) . ' of ' . $totalPages . ' &nbsp;·&nbsp; ' . $filteredTotal . ' guests total</span>'],
        'links' => ['#theme' => 'item_list', '#items' => $pagerItems, '#attributes' => ['class' => ['iqr-pager-links']]],
      ];
    }

    // Bulk action bar — uses JS to build GET URL with selected SIDs.
    $bulkBarHtml = '';
    if ($twilioEnabled && $canAdminister) {
      $bulkBaseUrl = Url::fromRoute('invitation_qr.send_bulk_twilio', ['node' => $node->id()])->toString();
      $bulkBarHtml = '
        <div class="iqr-bulk-bar">
          <span class="iqr-bulk-label">' . $this->t('With selected guests:') . '</span>
          <label class="iqr-bulk-type-label">' . $this->t('Message type') . '
            <select id="iqr-bulk-type" class="iqr-filter-select">
              <option value="invitation">📩 ' . $this->t('Send/Resend Invitation') . '</option>
              <option value="reminder">🔔 ' . $this->t('RSVP Reminder') . '</option>
              <option value="access_card">🎟️ ' . $this->t('Send/Resend Access Card') . '</option>
            </select>
          </label>
          <button type="button" class="button button--primary" id="iqr-bulk-send-btn"
            data-url="' . $bulkBaseUrl . '">
            📲 ' . $this->t('Send to Selected') . '
          </button>
          <span class="iqr-bulk-info" id="iqr-selected-count">0 ' . $this->t('selected') . '</span>
        </div>';
    }
    $build['bulk_actions_bar'] = ['#markup' => Markup::create($bulkBarHtml)];

    $build['#cache'] = ['max-age' => 0];
    $build['#attached']['library'][] = 'invitation_qr/invitation-qr.admin';
    $build['#attached']['html_head'][] = [[
      '#type'     => 'html_tag',
      '#tag'      => 'style',
      '#attributes' => [],
      '#children' => Markup::create('
        .iqr-filters { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; padding:12px 16px; background:#f5f5f5; border:1px solid #ddd; border-radius:4px; margin-bottom:16px; }
        .iqr-filter-label { display:flex; flex-direction:column; font-size:11px; font-weight:700; color:#555; gap:3px; text-transform:uppercase; letter-spacing:.4px; }
        .iqr-filter-select { padding:6px 8px; border:1px solid #ccc; border-radius:3px; font-size:13px; min-width:140px; background:#fff; }
        .iqr-filters .button { align-self:flex-end; margin-bottom:1px; }
        .iqr-pager { margin:16px 0; display:flex; flex-direction:column; gap:8px; }
        .iqr-pager-info { font-size:13px; color:#555; }
        .iqr-pager-links { list-style:none; margin:0; padding:0; display:flex; flex-wrap:wrap; gap:4px; }
        .iqr-pager-links li { margin:0; }
        .iqr-serial { font-weight:600; color:#888; font-size:12px; }
        .button--disabled { opacity:0.4; cursor:default; pointer-events:none; }
        .iqr-pager-current { cursor:default; pointer-events:none; }
        .button--danger { background:#c0392b !important; color:#fff !important; border-color:#a93226 !important; }
        .button--danger:hover { background:#a93226 !important; }
        .iqr-stat-chip--teal { background:#e0f5f5; border-color:#00897b; color:#00695c; }
        .iqr-submissions-table { border-collapse: collapse; width: 100%; }
        .iqr-submissions-table thead th {
          position: sticky;
          top: 0;
          z-index: 10;
          background: #1f1f1f;
          color: #fff;
          padding: 10px 8px;
          white-space: nowrap;
          box-shadow: 0 2px 4px rgba(0,0,0,0.2);
        }
        /* When Drupal toolbar is present, offset sticky header below it */
        body.toolbar-fixed .iqr-submissions-table thead th {
          top: 39px;
        }
        body.toolbar-fixed.toolbar-tray-open .iqr-submissions-table thead th {
          top: 79px;
        }
        .iqr-submissions-table thead th:first-child { border-radius: 4px 0 0 0; }
        .iqr-submissions-table thead th:last-child  { border-radius: 0 4px 0 0; }
        .iqr-bulk-bar { display:flex; flex-wrap:wrap; gap:12px; align-items:center; padding:12px 16px; background:#fff3cd; border:1px solid #ffc107; border-radius:4px; margin-top:12px; }
        .iqr-bulk-label { font-weight:600; font-size:13px; }
        .iqr-bulk-type-label { display:flex; flex-direction:column; font-size:11px; font-weight:700; color:#555; gap:3px; text-transform:uppercase; }
        .iqr-bulk-info { font-size:13px; color:#888; font-style:italic; margin-left:8px; }
        .iqr-bulk-info.has-selection { color:#1a73e8; font-weight:600; font-style:normal; }
      '),
    ], 'iqr_filter_styles'];

    $build['#attached']['html_head'][] = [[
      '#type'     => 'html_tag',
      '#tag'      => 'script',
      '#attributes' => [],
      '#children' => Markup::create("
        document.addEventListener('DOMContentLoaded', function() {
          var countEl   = document.getElementById('iqr-selected-count');
          var selectAll = document.getElementById('iqr-select-all');
          var sendBtn   = document.getElementById('iqr-bulk-send-btn');

          function getCheckboxes() {
            return document.querySelectorAll('input[name=\"sids[]\"]');
          }
          function getChecked() {
            return document.querySelectorAll('input[name=\"sids[]\"]:checked');
          }
          function updateCount() {
            var n = getChecked().length;
            if (countEl) {
              countEl.textContent = n + ' guest' + (n !== 1 ? 's' : '') + ' selected';
              countEl.classList.toggle('has-selection', n > 0);
            }
          }

          if (selectAll) {
            selectAll.addEventListener('change', function() {
              getCheckboxes().forEach(function(cb) { cb.checked = selectAll.checked; });
              updateCount();
            });
          }

          document.addEventListener('change', function(e) {
            if (e.target && e.target.name === 'sids[]') {
              updateCount();
              if (selectAll && !e.target.checked) selectAll.checked = false;
              if (selectAll) {
                var all = getCheckboxes();
                if (all.length > 0 && all.length === getChecked().length) selectAll.checked = true;
              }
            }
          });

          if (sendBtn) {
            sendBtn.addEventListener('click', function() {
              var checked = getChecked();
              if (checked.length === 0) {
                alert('Please select at least one guest first.');
                return;
              }
              var typeEl = document.getElementById('iqr-bulk-type');
              var type   = typeEl ? typeEl.value : 'invitation';
              var label  = type === 'reminder' ? 'RSVP reminder' : (type === 'access_card' ? 'access card' : 'invitation');
              if (!confirm('Send ' + label + ' to ' + checked.length + ' selected guest(s)?')) {
                return;
              }
              // Build GET URL with all selected SIDs and message type.
              var baseUrl = sendBtn.getAttribute('data-url');
              var params  = 'type=' + encodeURIComponent(type);
              checked.forEach(function(cb) {
                params += '&sids[]=' + encodeURIComponent(cb.value);
              });
              window.location.href = baseUrl + '?' + params;
            });
          }
        });
      "),
    ], 'iqr_bulk_js'];

    return $build;
  }

  /**
   * Stops any send action on a download-only event.
   *
   * Returns a redirect back to the Guest List (with a message) when the
   * event is download-only, or NULL to let the action carry on as normal.
   */
  protected function blockIfDownloadOnly(?NodeInterface $node): ?RedirectResponse {
    if ($node && $this->qrService->isDownloadOnly((int) $node->id())) {
      $this->messenger()->addWarning($this->t('"@title" is a download-only event — nothing is sent to WhatsApp. Untick "Download only" in Event Card Settings to send.', ['@title' => $node->label()]));
      return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
    }
    return NULL;
  }

  protected function blockIfDownloadOnlySubmission(int $sid): ?RedirectResponse {
    $sub = $this->entityTypeManager()->getStorage('webform_submission')->load($sid);
    $node = $sub ? $this->qrService->findParentNode($sub) : NULL;
    return ($node instanceof NodeInterface) ? $this->blockIfDownloadOnly($node) : NULL;
  }

  protected function buildEventMeta(NodeInterface $node): array {
    $items = [];

    $fieldLabels = [
      'field_event_type'  => 'Event Type',
      'field_event_date'  => 'Date',
      'field_event_venue' => 'Venue',
      'field_event_time'  => 'Time',
    ];

    foreach ($fieldLabels as $field => $label) {
      // Date may be a start–end range; venue may come from the address field.
      if ($field === 'field_event_date' || $field === 'field_event_venue') {
        $val = $field === 'field_event_date'
          ? $this->qrService->eventDateDisplay($node)
          : $this->qrService->eventVenueDisplay($node);
        if ($val !== '') {
          $items[] = '<strong>' . $label . ':</strong> ' . htmlspecialchars($val);
        }
        continue;
      }
      if ($node->hasField($field) && !$node->get($field)->isEmpty()) {
        $rawVal = (string) ($node->get($field)->first()->value ?? $node->get($field)->getString());
        // Format date fields as DD-MM-YYYY.
        $val = ($field === 'field_event_date') ? $this->qrService->formatEventDate($rawVal) : $rawVal;
        if ($val) {
          $items[] = '<strong>' . $label . ':</strong> ' . htmlspecialchars($val);
        }
      }
    }

    // Wedding-specific fields.
    $eventType = '';
    if ($node->hasField('field_event_type') && !$node->get('field_event_type')->isEmpty()) {
      $eventType = strtolower((string) ($node->get('field_event_type')->value ?? ''));
    }

    if ($eventType === 'wedding') {
      $weddingFields = [
        'field_bride_name'        => 'Bride',
        'field_groom_name'        => 'Groom',
        'field_bride_father_name' => "Bride's Father",
        'field_groom_mother_name' => "Groom's Mother",
      ];
      foreach ($weddingFields as $field => $label) {
        if ($node->hasField($field) && !$node->get($field)->isEmpty()) {
          $rawVal = (string) ($node->get($field)->first()->value ?? $node->get($field)->getString());
        // Format date fields as DD-MM-YYYY.
        $val = ($field === 'field_event_date') ? $this->qrService->formatEventDate($rawVal) : $rawVal;
          if ($val) {
            $items[] = '<strong>' . $label . ':</strong> ' . htmlspecialchars($val);
          }
        }
      }
    }

    if (empty($items)) {
      return [];
    }

    return [
      '#type'       => 'html_tag',
      '#tag'        => 'div',
      '#attributes' => ['class' => ['iqr-event-meta']],
      '#value'      => implode(' &nbsp;|&nbsp; ', $items),
    ];
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Bulk send invitation (existing)
  // ══════════════════════════════════════════════════════════════════════════

  public function sendBulkTwilio(NodeInterface $node, Request $request): RedirectResponse {
    if ($blocked = $this->blockIfDownloadOnly($node)) return $blocked;
    $config      = $this->config('invitation_qr.settings');
    $sids        = $request->query->all('sids') ?: [];
    $messageType = (string) ($request->query->get('type') ?? 'invitation');

    if (empty($sids)) {
      $this->messenger()->addWarning($this->t('No guests selected. Please tick the checkboxes next to the guests you want to message.'));
      return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
    }

    // Access cards always go through the send queue (unlike the synchronous
    // invitation/reminder paths below), so they get their own dedicated
    // handler rather than being bolted onto this loop's per-item $ok model.
    if ($messageType === 'access_card') {
      return $this->sendBulkAccessCards($node, $sids);
    }

    $sent = $failed = $skipped = $rateLimited = 0;
    $sentNames = [];
    $failedNames = [];

    foreach ($sids as $sid) {
      $sub = $this->entityTypeManager()->getStorage('webform_submission')->load((int) $sid);
      if (!$sub) { $skipped++; continue; }

      $data = $sub->getData();
      $name  = (\Drupal\invitation_qr\Service\InvitationQrService::guestName($data) ?: 'Guest');
      $phone = $data['phone_number'] ?? '';

      if (!$phone) { $skipped++; continue; }

      // This legacy synchronous bulk path never checked the daily WhatsApp
      // conversation cap at all (unlike the async Send All flow), which is
      // how real usage kept sailing past the configured/approved tier.
      // sendViaContentSid()/sendViaTwilio() now enforce the cap themselves
      // too, but checking here lets the whole batch stop cleanly with an
      // accurate count instead of quietly racking up "failed" sends.
      if ($this->qrService->isRateLimitReached($config, $phone)) {
        $rateLimited++;
        break;
      }

      if ($messageType === 'reminder') {
        // Send RSVP reminder — free-form message.
        $reminderTemplate = $config->get('rsvp_reminder_message')
          ?: 'Hi @name, please reply YES or NO to confirm your attendance at the event.';
        $message = str_replace('@name', $name, $reminderTemplate);

        $tempConfig = new class($config, $message) {
          private $cfg; private $msg;
          public function __construct($cfg, $msg) { $this->cfg = $cfg; $this->msg = $msg; }
          public function get($k) { return $k === 'twilio_message' ? $this->msg : $this->cfg->get($k); }
        };

        $ok = $this->qrService->sendViaTwilio($phone, $name, '', $tempConfig);
      }
      else {
        // Send/resend invitation card. No longer requires a stamped card
        // image — a card-less node sends via its resolved Twilio Content
        // Template instead (see sendInvitationCard()).
        $fid  = $data['stamped_card_fid'] ?? NULL;
        $cardUrl = '';
        if ($fid) {
          $file = $this->entityTypeManager()->getStorage('file')->load($fid);
          if ($file) {
            $cardUrl = $this->qrService->getAbsoluteFileUrl($file->getFileUri());
          }
        }

        $parentNode = $this->qrService->findParentNode($sub);
        $dataWithSid = array_merge($data, ['sid' => (int) $sid]);

        $ok = $parentNode
          ? $this->qrService->sendInvitationCard($phone, $name, $cardUrl, $parentNode, $config, $dataWithSid)
          : $this->qrService->sendViaTwilio($phone, $name, $cardUrl, $config);

        if ($ok) {
          $this->qrService->saveSubmissionField($sub, 'twilio_sent', 'yes');
        }
      }

      if ($ok) {
        $sent++;
        $sentNames[] = $name . ' (' . $phone . ')';
      }
      else {
        $failed++;
        $failedNames[] = $name . ' (' . $phone . ')';
      }
    }

    // Show exactly who was sent to.
    if ($sent > 0) {
      $typeLabel = $messageType === 'reminder' ? 'RSVP reminder' : 'invitation';
      $this->messenger()->addStatus($this->t(
        '@count @type sent successfully to: @names',
        [
          '@count' => $sent,
          '@type'  => $typeLabel,
          '@names' => implode(', ', $sentNames),
        ]
      ));
    }
    if ($failed > 0) {
      $this->messenger()->addError($this->t(
        '@count failed: @names — check logs for details.',
        ['@count' => $failed, '@names' => implode(', ', $failedNames)]
      ));
    }
    if ($skipped > 0) {
      $this->messenger()->addWarning($this->t(
        '@count skipped (missing phone number).', ['@count' => $skipped]
      ));
    }
    if ($rateLimited > 0) {
      $this->messenger()->addWarning($this->t(
        'Stopped early — daily WhatsApp conversation cap reached. The remaining selected guest(s) were not messaged; try again once the rolling 24h window has room, or check the observed rate limit in Settings.'
      ));
    }

    return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
  }

  /**
   * Bulk "Send/Resend Access Card" for a set of guests selected from the
   * bulk action bar. Mirrors sendSingleAccessCard()'s queue-based flow
   * (RSVP-decline guard, force-resend via resendAccessCard(), then drain
   * the queue immediately) but batched: every selected guest is queued
   * first, the queue is drained once for the whole batch, and outcomes are
   * read back from each guest's send state afterward — unlike the
   * synchronous invitation/reminder branches above, which know success or
   * failure immediately from Twilio's response within the loop itself.
   */
  protected function sendBulkAccessCards(NodeInterface $node, array $sids): RedirectResponse {
    $queued = [];
    $sent = $failed = $skipped = $declined = 0;
    $sentNames = [];
    $failedNames = [];

    foreach ($sids as $sid) {
      $sid = (int) $sid;
      $sub = $this->entityTypeManager()->getStorage('webform_submission')->load($sid);
      if (!$sub) { $skipped++; continue; }

      // Block access card send if guest declined RSVP — same guard as the
      // single-guest Send Access button.
      $data = $sub->getData();
      if (($data['rsvp'] ?? '') === 'no') {
        $declined++;
        continue;
      }

      // Force-resend: clears any prior sent/failed state and re-queues,
      // matching the "Send/Resend Access Card" label — same semantics as
      // the bulk invitation option above, which also always (re)sends
      // rather than requiring an explicit resend flag.
      if ($this->qrService->resendAccessCard($sid)) {
        $queued[] = $sid;
      }
      else {
        $skipped++;
      }
    }

    if (!empty($queued)) {
      // Process exactly what we just queued — mirrors the fixed-batch-size
      // pattern used by the other batch-send actions in this controller.
      $this->processSendQueueNow(count($queued));
    }

    foreach ($queued as $sid) {
      $sub  = $this->entityTypeManager()->getStorage('webform_submission')->load($sid);
      $data = $sub ? $sub->getData() : [];
      $name  = (\Drupal\invitation_qr\Service\InvitationQrService::guestName($data) ?: 'Guest');
      $phone = $data['phone_number'] ?? '';
      $state = $this->qrService->getAccessSendState($sid);

      if ($state === 'sent') {
        $sent++;
        $sentNames[] = $name . ' (' . $phone . ')';
      }
      elseif ($state === 'failed') {
        $failed++;
        $failedNames[] = $name . ' (' . $phone . ')';
      }
      // else: still 'unsent'/'sending' — the daily WhatsApp cap was hit
      // mid-batch and this guest's job was safely put back for automatic
      // retry later (see processSendQueueItem()'s SuspendQueueException
      // handling), same as the async Send All Access Cards flow.
    }

    if ($sent > 0) {
      $this->messenger()->addStatus($this->t(
        '@count access card(s) sent successfully to: @names',
        ['@count' => $sent, '@names' => implode(', ', $sentNames)]
      ));
    }
    if ($failed > 0) {
      $this->messenger()->addError($this->t(
        '@count failed: @names — check logs for details.',
        ['@count' => $failed, '@names' => implode(', ', $failedNames)]
      ));
    }
    if ($declined > 0) {
      $this->messenger()->addWarning($this->t(
        '@count guest(s) skipped — they declined the invitation.', ['@count' => $declined]
      ));
    }
    if ($skipped > 0) {
      $this->messenger()->addWarning($this->t(
        '@count skipped (missing submission, invalid phone, or already in progress).', ['@count' => $skipped]
      ));
    }
    $remaining = count($queued) - $sent - $failed;
    if ($remaining > 0) {
      $this->messenger()->addWarning($this->t(
        '@count guest(s) not yet sent — daily WhatsApp conversation cap reached mid-batch; they were queued for automatic retry.',
        ['@count' => $remaining]
      ));
    }

    return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Send ALL access cards (manual trigger)
  // ══════════════════════════════════════════════════════════════════════════

  public function sendAllAccessCards(NodeInterface $node): RedirectResponse {
    if ($blocked = $this->blockIfDownloadOnly($node)) return $blocked;
    $queue    = \Drupal::queue(InvitationQrService::SEND_QUEUE_NAME);
    $stateKey = 'invitation_qr.send_access_total_' . $node->id();
    $doneKey  = 'invitation_qr.send_access_done_' . $node->id();
    $stored   = \Drupal::state()->get($stateKey, 0);
    $stored   = $this->clearStaleBatchState($stored, $queue, [$stateKey, $doneKey, $stateKey . '_declined']);

    // Only queue if no send batch is already in progress.
    if ($stored === 0) {
      $submissions = $this->qrService->getSubmissionsForNode($node->id());
      $queued = $skipped = $declined = 0;

      // Clear stale queue items first so counter is accurate.
      $queue->deleteQueue();

      foreach ($submissions as $sub) {
        $sid = (int) $sub->id();
        $db  = \Drupal::database();

        // Skip declined guests.
        $rsvp = $sub->getData()['rsvp'] ?? '';
        if ($rsvp === 'no') { $declined++; continue; }

        $fid = $db->select('webform_submission_data', 'w')
          ->fields('w', ['value'])
          ->condition('sid', $sid)
          ->condition('name', 'access_card_fid')
          ->condition('property', '')->condition('delta', 0)
          ->execute()->fetchField();

        // Fall back to the bare QR (qr_fid) when there's no access_card
        // image to stamp the QR onto — a node with no access-card design
        // still needs guests to receive a scannable QR.
        if (!$fid) {
          $fid = $db->select('webform_submission_data', 'w')
            ->fields('w', ['value'])
            ->condition('sid', $sid)
            ->condition('name', 'qr_fid')
            ->condition('property', '')->condition('delta', 0)
            ->execute()->fetchField();
        }

        if (!$fid) { $skipped++; continue; }

        $this->qrService->queueAccessCardSend($sid) ? $queued++ : $skipped++;
      }

      \Drupal::state()->set($stateKey, $queued);
      \Drupal::state()->set($doneKey, 0);
      \Drupal::state()->set($stateKey . '_declined', $declined);
      $stored = $queued;

      if ($queued === 0) {
        $this->messenger()->addWarning($this->t(
          'No access cards to send. @skipped skipped. @declined declined.',
          ['@skipped' => $skipped, '@declined' => $declined]
        ));
        return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
      }

      $this->qrService->registerActiveSendBatch($node->id(), 'access', $queued);
    }

    // Process next batch of 30 — measure exactly how many were processed.
    $beforeCount = $queue->numberOfItems();
    $this->processSendQueueNow(30);
    $afterCount = $queue->numberOfItems();
    $batchDone  = $beforeCount - $afterCount;

    // Increment running done counter in State.
    $totalDone = \Drupal::state()->get($doneKey, 0) + $batchDone;
    \Drupal::state()->set($doneKey, $totalDone);

    $remaining = $afterCount;
    $declined  = \Drupal::state()->get($stateKey . '_declined', 0);

    if ($remaining > 0) {
      $this->messenger()->addWarning($this->t(
        'Sent @done of @total access cards. @remaining still queued — click Send Access Cards again to continue, or set up the Auto-Resume URL in Settings so this finishes on its own. @declined excluded (declined).',
        ['@done' => $totalDone, '@total' => $stored, '@remaining' => $remaining, '@declined' => $declined]
      ));
    }
    else {
      \Drupal::state()->delete($stateKey);
      \Drupal::state()->delete($doneKey);
      \Drupal::state()->delete($stateKey . '_declined');
      $this->qrService->clearActiveSendBatch($node->id(), 'access');
      $this->qrService->notifySendCampaignComplete($node, 'access', $stored);
      $this->messenger()->addStatus($this->t(
        'All @total access card(s) sent. @declined excluded (RSVP declined).',
        ['@total' => $stored, '@declined' => $declined]
      ));
    }

    return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Send single access card (manual)
  // ══════════════════════════════════════════════════════════════════════════

  public function sendSingleAccessCard(int $submission, Request $request): RedirectResponse {
    if ($blocked = $this->blockIfDownloadOnlySubmission($submission)) return $blocked;
    $sub = $this->entityTypeManager()->getStorage('webform_submission')->load($submission);
    if (!$sub) {
      $this->messenger()->addError($this->t('Submission not found.'));
      return $this->redirect('invitation_qr.all_events');
    }

    // Block access card send if guest declined RSVP.
    $data = $sub->getData();
    if (($data['rsvp'] ?? '') === 'no') {
      $this->messenger()->addWarning($this->t(
        '@name has declined the invitation — access card not sent.',
        ['@name' => (\Drupal\invitation_qr\Service\InvitationQrService::guestName($data) ?: 'This guest')]
      ));
      $node   = $this->qrService->findParentNode($sub);
      $route  = $node ? 'invitation_qr.submissions_list' : 'invitation_qr.all_events';
      $params = $node ? ['node' => $node->id()] : [];
      return $this->redirect($route, $params);
    }

    // If ?resend=1, clear the sent flag so the idempotency check allows re-send.
    if ($request->query->get('resend') === '1') {
      $this->qrService->clearAccessSentFlag($sub);
      $this->qrService->resetAccessSendState($submission);
    }

    $queued = $this->qrService->queueAccessCardSend($submission);

    if ($queued) {
      // Process immediately — user clicked the button, they expect instant action.
      $this->processSendQueueNow();
      $data = $sub->getData();
      $this->messenger()->addStatus($this->t(
        'Access card sent to @name (@phone).',
        ['@name' => \Drupal\invitation_qr\Service\InvitationQrService::guestName($data), '@phone' => $data['phone_number'] ?? '']
      ));
    }
    else {
      $state = $this->qrService->getAccessSendState($submission);
      if ($state === 'sending') {
        $this->messenger()->addWarning($this->t('Access card is already being sent — please wait.'));
      }
      else {
        $this->messenger()->addWarning($this->t('Access card already sent. Use Resend to send again.'));
      }
    }

    $node   = $this->qrService->findParentNode($sub);
    $route  = $node ? 'invitation_qr.submissions_list' : 'invitation_qr.all_events';
    $params = $node ? ['node' => $node->id()] : [];
    return $this->redirect($route, $params);
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Ad-hoc send to arbitrary number
  // ══════════════════════════════════════════════════════════════════════════

  public function sendAdhocTwilio(NodeInterface $node, Request $request): RedirectResponse {
    if ($blocked = $this->blockIfDownloadOnly($node)) return $blocked;
    $config  = $this->config('invitation_qr.settings');
    $phone   = trim($request->request->get('adhoc_phone', ''));
    $sid     = (int) $request->request->get('adhoc_sid', 0);
    $message = trim($request->request->get('adhoc_message', ''));

    // The reply box on a guest's History page posts here too (so staff can
    // answer without leaving that page) and sets this flag so we send them
    // back to that same page afterwards instead of the Guest List. This is
    // deliberately a fixed flag rather than a free-form redirect URL taken
    // from user input — an arbitrary "destination" field would be an
    // open-redirect risk. We only ever choose between two routes we build
    // ourselves, server-side.
    $returnToHistory = $request->request->get('adhoc_return') === 'history' && $sid;
    $redirectBack = function () use ($returnToHistory, $node, $sid) {
      return $returnToHistory
        ? $this->redirect('invitation_qr.reply_history', ['node' => $node->id(), 'submission' => $sid])
        : $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
    };

    if (!$phone) {
      $this->messenger()->addError($this->t('Phone number is required.'));
      return $redirectBack();
    }

    $cardUrl = '';
    $name    = '';
    $sub     = NULL;
    if ($sid) {
      $sub  = $this->entityTypeManager()->getStorage('webform_submission')->load($sid);
      if ($sub) {
        $data    = $sub->getData();
        $name    = \Drupal\invitation_qr\Service\InvitationQrService::guestName($data);
        $fid     = $data['stamped_card_fid'] ?? NULL;
        $file    = $fid ? $this->entityTypeManager()->getStorage('file')->load($fid) : NULL;
        $cardUrl = $file ? $this->qrService->getAbsoluteFileUrl($file->getFileUri()) : '';
      }
    }

    // The submission-ID field above is optional (it's really only there to
    // attach a stamped card) and easy to leave blank — e.g. typing straight
    // into "Send to a specific number" instead of clicking a guest's "↩
    // Reply" link first. Without a resolved $sub, logReply() below has
    // nothing to attach the staff's reply to, so it would silently never
    // show up in that guest's conversation history even though the message
    // itself sends fine. Fall back to a phone-number match — the same
    // approach the inbound webhook already uses — so history logging never
    // silently depends on that field being filled in.
    if (!$sub && $phone) {
      $normalizedPhone = preg_replace('/[^0-9+]/', '', $phone);
      if ($normalizedPhone && !str_starts_with($normalizedPhone, '+')) {
        $normalizedPhone = '+' . $normalizedPhone;
      }
      if ($normalizedPhone) {
        $sub = $this->qrService->findSubmissionByPhone($normalizedPhone);
        if ($sub) {
          $name = $name ?: \Drupal\invitation_qr\Service\InvitationQrService::guestName($sub->getData());
        }
      }
    }

    // If staff typed a custom message, send that literal text instead of the
    // configured invitation/access-card template. Leave blank to keep the
    // old behaviour (template message, optionally with the card attached).
    $ok = $this->qrService->sendViaTwilio($phone, $name, $cardUrl, $config, $message);

    // Record staff's own reply in the conversation history so the thread on
    // the RSVP Dashboard shows both sides, not just the guest's messages.
    if ($ok && $sub && trim($message) !== '') {
      $this->qrService->logReply($sub, 'out', $message, $phone);
    }

    if ($ok) {
      $this->messenger()->addStatus($this->t('Message sent to @phone.', ['@phone' => $phone]));
    }
    else {
      $this->messenger()->addError($this->t('Failed to send to @phone — check logs.', ['@phone' => $phone]));
    }

    return $redirectBack();
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Existing actions
  // ══════════════════════════════════════════════════════════════════════════

  /**
   * Guards against stale "batch in progress" state left behind by an
   * abandoned/interrupted run, or a queue that got cleared (deploy, cache
   * rebuild, drush updb, etc.) without its matching State entries being
   * cleared alongside it. Every batch action below (restamp, process
   * unstamped, generate all, send all invitations/access cards) persists a
   * "total queued" count in State and only re-scans the guest list when
   * that count is 0 — otherwise it assumes a run is already in progress
   * and just keeps draining the existing queue. If that stored count is
   * stale (> 0) while the actual queue is empty, that assumption is wrong:
   * the code would skip re-scanning, process zero items, and still report
   * a "done" message using the stale stored total — exactly as if
   * everything had already been handled, even though nothing in this run
   * actually happened. Trusting the queue's real item count instead of a
   * separately-persisted counter avoids that silent no-op.
   */
  protected function clearStaleBatchState(int $storedTotal, \Drupal\Core\Queue\QueueInterface $queue, array $stateKeys): int {
    if ($storedTotal > 0 && $queue->numberOfItems() === 0) {
      foreach ($stateKeys as $key) {
        \Drupal::state()->delete($key);
      }
      return 0;
    }
    return $storedTotal;
  }

  /**
   * Whether a guest's invitation card would ever actually receive a
   * per-guest name-overlay stamp (and therefore a stamped_card_fid).
   * Mirrors the exact condition InvitationQrService::processSubmission()
   * uses to decide whether to stamp at all: a node with no invitation-card
   * image, name-overlay turned off globally, or a guest with no name to
   * overlay, never gets — and never needs — a stamped_card_fid. Sending
   * still happens for these guests via the resolved Twilio Content
   * Template (or the raw uploaded card), independent of stamping.
   *
   * Treating "no stamped_card_fid" as "still needs stamping" without this
   * check means such guests get endlessly re-queued as unstamped on every
   * click of Process Unstamped, and permanently inflate the "Not Stamped"
   * dashboard count — there's nothing actually pending for them.
   */
  protected function invitationOverlayApplies(array $submissionData, bool $nodeHasInvCardImg, $config): bool {
    return $nodeHasInvCardImg
      && (bool) $config->get('name_enabled')
      && !empty(\Drupal\invitation_qr\Service\InvitationQrService::guestName($submissionData));
  }

  /**
   * Re-stamps access cards for all guests in a node.
   * Clears access_card_fid so processSubmission() re-stamps with current
   * node access card design and QR position. Never touches invitation card
   * or twilio_sent — no sends are triggered.
   */
  public function restampAccessCards(NodeInterface $node): RedirectResponse {
    $queue       = \Drupal::queue(InvitationQrService::QUEUE_NAME);
    $stateKey    = 'invitation_qr.restamp_total_' . $node->id();
    $storedTotal = \Drupal::state()->get($stateKey, 0);
    $storedTotal = $this->clearStaleBatchState($storedTotal, $queue, [$stateKey]);

    // Only clear DB flags and re-queue if no restamp is in progress.
    if ($storedTotal === 0) {
      $submissions = $this->qrService->getSubmissionsForNode($node->id());
      $total       = count($submissions);

      // Clear the queue first to remove any stale leftover items.
      $queue->deleteQueue();

      foreach ($submissions as $sub) {
        $sid = (int) $sub->id();

        // Load and delete old access card file from disk.
        $oldFid = \Drupal::database()->select('webform_submission_data', 'w')
          ->fields('w', ['value'])
          ->condition('sid', $sid)
          ->condition('name', 'access_card_fid')
          ->condition('property', '')
          ->condition('delta', 0)
          ->execute()
          ->fetchField();

        if ($oldFid) {
          $oldFile = $this->entityTypeManager()->getStorage('file')->load((int) $oldFid);
          if ($oldFile) {
            $oldFile->delete();
          }
        }

        // Clear access_card_fid so processSubmission() guard allows re-stamp.
        \Drupal::database()->delete('webform_submission_data')
          ->condition('sid', $sid)
          ->condition('name', 'access_card_fid')
          ->condition('property', '')
          ->condition('delta', 0)
          ->execute();

        // Clear static entity cache so processSubmission reads fresh data.
        $this->entityTypeManager()->getStorage('webform_submission')->resetCache([$sid]);

        // Queue for re-stamping.
        $this->qrService->queueSubmission($sid);
      }

      // Store total BEFORE processing so subsequent clicks have correct number.
      \Drupal::state()->set($stateKey, $total);
      $storedTotal = $total;
    }

    // Process next batch.
    $this->processQueueInBatches(30);
    $remaining = $queue->numberOfItems();
    $done      = $storedTotal - $remaining;

    if ($remaining > 0) {
      $this->messenger()->addWarning($this->t(
        'Re-stamped @done of @total guests. @remaining still queued — click Re-stamp Access Cards again to continue.',
        ['@done' => $done, '@total' => $storedTotal, '@remaining' => $remaining]
      ));
    }
    else {
      \Drupal::state()->delete($stateKey);
      $this->messenger()->addStatus($this->t(
        'All @n access card(s) re-stamped with new position/design. No invitations were affected.',
        ['@n' => $storedTotal]
      ));
    }

    return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
  }

  /**
   * Processes guests still needing an invitation name-overlay stamp.
   * Deliberately scoped to invitation status ONLY — see
   * invitationOverlayApplies() for why that's conditional (name_enabled,
   * guest has a name), unlike access-card stamping which is handled
   * entirely separately by processUnstampedAccess() below.
   */
  public function processUnstamped(NodeInterface $node): RedirectResponse {
    $queue       = \Drupal::queue(InvitationQrService::QUEUE_NAME);
    $stateKey    = 'invitation_qr.unstamped_total_' . $node->id();
    $doneKey     = 'invitation_qr.unstamped_done_' . $node->id();
    $storedTotal = \Drupal::state()->get($stateKey, 0);
    $storedTotal = $this->clearStaleBatchState($storedTotal, $queue, [$stateKey, $doneKey]);

    // Only scan and queue on the FIRST click — subsequent clicks just process.
    if ($storedTotal === 0) {
      $submissions = $this->qrService->getSubmissionsForNode($node->id());
      $count = 0;

      // Clear any stale queue items from a previous incomplete run.
      $queue->deleteQueue();

      // A card-less node (no invitation_card field value) can never produce
      // a stamped image — without this check it would show as perpetually
      // "unstamped" on every click even though there's nothing left to do
      // for it.
      $config       = $this->config('invitation_qr.settings');
      $invCardField = $config->get('invitation_card_field') ?: 'field_invitation_card';

      foreach ($submissions as $sub) {
        $sid = (int) $sub->id();

        $parentNode = $this->qrService->findParentNode($sub);
        $nodeHasInvCardImg = $parentNode && $parentNode->hasField($invCardField) && !$parentNode->get($invCardField)->isEmpty();

        $subData    = $sub->getData();
        $hasInvCard = !empty($subData['stamped_card_fid']);

        // Only actually needs (re-)queuing when overlay stamping genuinely
        // applies to this guest and hasn't happened yet — see
        // invitationOverlayApplies() docblock. Without this, a guest whose
        // invitation will never get a stamped_card_fid (no overlay needed,
        // or no name to overlay) gets queued and reprocessed forever,
        // without ever counting as "done".
        if ($this->invitationOverlayApplies($subData, $nodeHasInvCardImg, $config) && !$hasInvCard) {
          $this->qrService->queueSubmission($sid);
          $count++;
        }
      }

      if ($count === 0) {
        $this->messenger()->addStatus($this->t('All invitation cards are already stamped — nothing to process.'));
        return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
      }

      \Drupal::state()->set($stateKey, $count);
      \Drupal::state()->set($doneKey, 0);
      $storedTotal = $count;
    }

    // Process next batch of 30.
    $beforeCount = $queue->numberOfItems();
    $processed   = $this->processQueueInBatches(30);
    $afterCount  = $queue->numberOfItems();
    $totalDone   = \Drupal::state()->get($doneKey, 0) + ($beforeCount - $afterCount);
    \Drupal::state()->set($doneKey, $totalDone);

    $remaining = $afterCount;

    if ($remaining > 0) {
      $this->messenger()->addWarning($this->t(
        'Stamped @done of @total invitation(s). @remaining still queued — click Process Unstamped Invitations again to continue.',
        ['@done' => $totalDone, '@total' => $storedTotal, '@remaining' => $remaining]
      ));
    }
    else {
      \Drupal::state()->delete($stateKey);
      \Drupal::state()->delete($doneKey);
      $this->messenger()->addStatus($this->t(
        'All @n unstamped invitation(s) processed successfully. No access cards were affected.', ['@n' => $storedTotal]
      ));
    }

    return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
  }

  /**
   * Processes guests still needing their access card QR-stamped.
   * Deliberately independent of processUnstamped() above — access-card
   * stamping isn't conditional the way invitation name-overlay is: every
   * guest on a node that has an access card image is meant to get their
   * own uniquely-QR-stamped card for check-in, so its backlog is tracked
   * and actioned on its own rather than folded into invitation status.
   */
  public function processUnstampedAccess(NodeInterface $node): RedirectResponse {
    $queue       = \Drupal::queue(InvitationQrService::QUEUE_NAME);
    $stateKey    = 'invitation_qr.access_unstamped_total_' . $node->id();
    $doneKey     = 'invitation_qr.access_unstamped_done_' . $node->id();
    $storedTotal = \Drupal::state()->get($stateKey, 0);
    $storedTotal = $this->clearStaleBatchState($storedTotal, $queue, [$stateKey, $doneKey]);

    if ($storedTotal === 0) {
      $submissions = $this->qrService->getSubmissionsForNode($node->id());
      $count = 0;

      $queue->deleteQueue();

      $config          = $this->config('invitation_qr.settings');
      $accessCardField = $config->get('access_card_field') ?: 'field_access_card';

      foreach ($submissions as $sub) {
        $sid = (int) $sub->id();
        $db  = \Drupal::database();

        $parentNode = $this->qrService->findParentNode($sub);
        $nodeHasAccessCardImg = $parentNode && $parentNode->hasField($accessCardField) && !$parentNode->get($accessCardField)->isEmpty();

        $hasAccessCard = (bool) $db->select('webform_submission_data', 'w')
          ->fields('w', ['value'])
          ->condition('sid', $sid)
          ->condition('name', 'access_card_fid')
          ->condition('property', '')->condition('delta', 0)
          ->execute()->fetchField();

        if ($nodeHasAccessCardImg && !$hasAccessCard) {
          $this->qrService->queueSubmission($sid);
          $count++;
        }
      }

      if ($count === 0) {
        $this->messenger()->addStatus($this->t('All access cards are already stamped — nothing to process.'));
        return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
      }

      \Drupal::state()->set($stateKey, $count);
      \Drupal::state()->set($doneKey, 0);
      $storedTotal = $count;
    }

    $beforeCount = $queue->numberOfItems();
    $processed   = $this->processQueueInBatches(30);
    $afterCount  = $queue->numberOfItems();
    $totalDone   = \Drupal::state()->get($doneKey, 0) + ($beforeCount - $afterCount);
    \Drupal::state()->set($doneKey, $totalDone);

    $remaining = $afterCount;

    if ($remaining > 0) {
      $this->messenger()->addWarning($this->t(
        'Stamped @done of @total access card(s). @remaining still queued — click Process Unstamped Access Cards again to continue.',
        ['@done' => $totalDone, '@total' => $storedTotal, '@remaining' => $remaining]
      ));
    }
    else {
      \Drupal::state()->delete($stateKey);
      \Drupal::state()->delete($doneKey);
      $this->messenger()->addStatus($this->t(
        'All @n unstamped access card(s) processed successfully. No invitations were affected.', ['@n' => $storedTotal]
      ));
    }

    return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
  }

  /**
   * Re-generates invitation cards for every guest in the node — this is the
   * invitation-side counterpart to "Re-stamp Access Cards" (use it after
   * changing the invitation card image or name-overlay settings). It queues
   * ALL guests unconditionally (no skip for already-stamped), but
   * processSubmission() itself still only actually re-stamps a guest's
   * invitation if they haven't been sent yet — once sent, an invitation is
   * frozen and this never touches it. Access cards are unaffected: this
   * only backfills a missing access_card_fid, never redoes an existing one
   * — that's what "Process Unstamped Access Cards" / "Re-stamp Access
   * Cards" are for.
   */
  public function generateAll(NodeInterface $node): RedirectResponse {
    $queue       = \Drupal::queue(InvitationQrService::QUEUE_NAME);
    $stateKey    = 'invitation_qr.genall_total_' . $node->id();
    $doneKey     = 'invitation_qr.genall_done_' . $node->id();
    $storedTotal = \Drupal::state()->get($stateKey, 0);
    $storedTotal = $this->clearStaleBatchState($storedTotal, $queue, [$stateKey, $doneKey]);

    if ($storedTotal === 0) {
      $queue->deleteQueue();
      $count = $this->qrService->queueAllForNode($node->id());
      if ($count === 0) {
        $this->messenger()->addStatus($this->t('No guests found for this event.'));
        return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
      }
      \Drupal::state()->set($stateKey, $count);
      \Drupal::state()->set($doneKey, 0);
      $storedTotal = $count;
    }

    $beforeCount = $queue->numberOfItems();
    $this->processQueueInBatches(30);
    $afterCount = $queue->numberOfItems();
    $totalDone  = \Drupal::state()->get($doneKey, 0) + ($beforeCount - $afterCount);
    \Drupal::state()->set($doneKey, $totalDone);
    $remaining = $afterCount;

    if ($remaining > 0) {
      $this->messenger()->addWarning($this->t(
        'Processed @done of @total. @remaining still queued — click Re-Generate All Invitations again to continue.',
        ['@done' => $totalDone, '@total' => $storedTotal, '@remaining' => $remaining]
      ));
    }
    else {
      \Drupal::state()->delete($stateKey);
      \Drupal::state()->delete($doneKey);
      $this->messenger()->addStatus($this->t('@n invitation(s) re-generated. Access cards were not affected.', ['@n' => $storedTotal]));
    }
    return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
  }

  public function sendAllTwilio(NodeInterface $node): RedirectResponse {
    if ($blocked = $this->blockIfDownloadOnly($node)) return $blocked;
    $queue    = \Drupal::queue(InvitationQrService::SEND_QUEUE_NAME);
    $stateKey = 'invitation_qr.send_inv_total_' . $node->id();
    $stored   = \Drupal::state()->get($stateKey, 0);
    $stored   = $this->clearStaleBatchState($stored, $queue, [$stateKey]);

    // Only queue if no send batch is already in progress.
    if ($stored === 0) {
      $submissions = $this->qrService->getSubmissionsForNode($node->id());
      $queued = $skipped = 0;

      // Clear stale queue items first.
      $queue->deleteQueue();

      foreach ($submissions as $sub) {
        // No longer requires a stamped card image — queueInvitationSend()
        // already validates the phone number and idempotency itself; a
        // node with no invitation_card field sends via its resolved Twilio
        // Content Template instead of a stamped image.
        $this->qrService->queueInvitationSend((int) $sub->id()) ? $queued++ : $skipped++;
      }

      \Drupal::state()->set($stateKey, $queued);
      $stored = $queued;

      if ($queued === 0) {
        $this->messenger()->addWarning($this->t(
          'No invitations to send. @skipped skipped (already sent or not ready).',
          ['@skipped' => $skipped]
        ));
        return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
      }

      $this->qrService->registerActiveSendBatch($node->id(), 'invitation', $queued);
    }

    // Process next batch of 30.
    $this->processSendQueueNow(30);
    $remaining = $queue->numberOfItems();
    $done      = $stored - $remaining;

    if ($remaining > 0) {
      $this->messenger()->addWarning($this->t(
        'Sent @done of @total invitations. @remaining still queued — click Send Invitations again to continue, or set up the Auto-Resume URL in Settings so this finishes on its own.',
        ['@done' => $done, '@total' => $stored, '@remaining' => $remaining]
      ));
    }
    else {
      \Drupal::state()->delete($stateKey);
      $this->qrService->clearActiveSendBatch($node->id(), 'invitation');
      $this->qrService->notifySendCampaignComplete($node, 'invitation', $stored);
      $this->messenger()->addStatus($this->t(
        'All @total invitation(s) sent successfully.',
        ['@total' => $stored]
      ));
    }

    return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
  }

  public function sendSingleTwilio(int $submission, Request $request): RedirectResponse {
    if ($blocked = $this->blockIfDownloadOnlySubmission($submission)) return $blocked;
    $sub = $this->entityTypeManager()->getStorage('webform_submission')->load($submission);
    if (!$sub) {
      $this->messenger()->addError($this->t('Submission not found.'));
      return $this->redirect('invitation_qr.all_events');
    }

    // If ?resend=1, clear the sent flag so the idempotency check allows re-send.
    if ($request->query->get('resend') === '1') {
      $this->qrService->clearInvSentFlag($sub);
      $this->qrService->resetInvSendState($submission);
    }

    $queued = $this->qrService->queueInvitationSend($submission);

    if ($queued) {
      // Process immediately — user clicked the button, they expect instant action.
      $this->processSendQueueNow();
      $data = $sub->getData();
      $this->messenger()->addStatus($this->t(
        'Invitation sent to @name (@phone).',
        ['@name' => \Drupal\invitation_qr\Service\InvitationQrService::guestName($data), '@phone' => $data['phone_number'] ?? '']
      ));
    }
    else {
      $state = $this->qrService->getInvSendState($submission);
      if ($state === 'sending') {
        $this->messenger()->addWarning($this->t('Invitation is already being sent — please wait.'));
      }
      else {
        $this->messenger()->addWarning($this->t('Invitation already sent. Use Resend to send again.'));
      }
    }

    $node   = $this->qrService->findParentNode($sub);
    $route  = $node ? 'invitation_qr.submissions_list' : 'invitation_qr.all_events';
    $params = $node ? ['node' => $node->id()] : [];
    return $this->redirect($route, $params);
  }

  // ══════════════════════════════════════════════════════════════════════════
  // RSVP Dashboard
  // ══════════════════════════════════════════════════════════════════════════

  /**
   * Counts guests whose last free-text reply arrived after this node's RSVP
   * Dashboard was last opened — drives the "🔴 N new" badge on the guest
   * list page so a new reply doesn't sit unnoticed.
   */
  protected function countUnreadReplies(iterable $submissions, int $nodeId): int {
    $lastViewed = (int) \Drupal::state()->get('invitation_qr.rsvp_last_viewed_' . $nodeId, 0);
    $count = 0;
    foreach ($submissions as $sub) {
      $d = $sub->getData();
      $replyTime = (int) ($d['last_reply_time'] ?? 0);
      if ($replyTime > $lastViewed) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Maps a sortable column key to a comparable value from a submission's data.
   *
   * $replyCount is the real total-message count from getReplyCounts() —
   * NOT the rsvp_reply_count field, which only tracks yes/no replies and
   * never moves for free-text-only guests (see getReplyCounts() docblock).
   */
  protected function rsvpSortValue(array $d, string $key, int $replyCount = 0) {
    switch ($key) {
      case 'name':         return mb_strtolower((string) (\Drupal\invitation_qr\Service\InvitationQrService::guestName($d)));
      case 'phone':        return (string) ($d['phone_number'] ?? '');
      case 'email':        return mb_strtolower((string) ($d['email'] ?? ''));
      case 'replies':      return $replyCount;
      case 'rsvp_time':    return (int) ($d['rsvp_time'] ?? 0);
      case 'message':      return mb_strtolower((string) ($d['last_reply_body'] ?? ''));
      case 'message_time': return (int) ($d['last_reply_time'] ?? 0);
      default:             return 0;
    }
  }

  /**
   * Sorts an array of webform submissions by one of the rsvpSortValue() keys.
   */
  protected function sortSubmissionsBy(array $subs, string $key, string $order, array $replyCounts = []): array {
    usort($subs, function ($a, $b) use ($key, $order, $replyCounts) {
      $va = $this->rsvpSortValue($a->getData(), $key, $replyCounts[$a->id()] ?? 0);
      $vb = $this->rsvpSortValue($b->getData(), $key, $replyCounts[$b->id()] ?? 0);
      if ($va === $vb) {
        return 0;
      }
      $cmp = ($va < $vb) ? -1 : 1;
      return $order === 'desc' ? -$cmp : $cmp;
    });
    return $subs;
  }

  /**
   * Builds a clickable column header that toggles sort order, preserving
   * every other query param so switching sort doesn't reset your page/filter.
   */
  protected function rsvpSortLink($label, ?string $key, string $currentSort, string $currentOrder, NodeInterface $node, Request $request) {
    if ($key === NULL) {
      return $label;
    }
    $nextOrder = ($currentSort === $key && $currentOrder === 'asc') ? 'desc' : 'asc';
    $arrow     = $currentSort === $key ? ($currentOrder === 'asc' ? ' ▲' : ' ▼') : '';
    $query     = $request->query->all();
    unset($query['page']);
    $query['sort']  = $key;
    $query['order'] = $nextOrder;

    return [
      'data' => [
        '#type'  => 'link',
        '#title' => $label . $arrow,
        '#url'   => Url::fromRoute('invitation_qr.rsvp_dashboard', ['node' => $node->id()], ['query' => $query]),
      ],
    ];
  }

  public function rsvpDashboard(NodeInterface $node, Request $request): array {
    $submissions = $this->qrService->getSubmissionsForNode($node->id());

    // Viewing the dashboard clears the "new reply" badge on the guest list.
    \Drupal::state()->set('invitation_qr.rsvp_last_viewed_' . $node->id(), \Drupal::time()->getCurrentTime());

    // Default sort: most recently-replied guests first, so new free-text
    // messages are easy to spot without scrolling — click any column header
    // to change it.
    $allowedSortKeys = ['name', 'phone', 'email', 'replies', 'rsvp_time', 'message', 'message_time'];
    $sortKey = (string) $request->query->get('sort', 'message_time');
    if (!in_array($sortKey, $allowedSortKeys, TRUE)) {
      $sortKey = 'message_time';
    }
    $sortOrder = $request->query->get('order') === 'asc' ? 'asc' : 'desc';
    $pageSize  = 50;

    // Search across name / phone / email / last free-text message so staff
    // can jump straight to a guest instead of scrolling through pages.
    $search = trim((string) $request->query->get('search', ''));
    if ($search !== '') {
      $needle = strtolower($search);
      $submissions = array_filter($submissions, function ($sub) use ($needle) {
        $d   = $sub->getData();
        $hay = strtolower(
          (\Drupal\invitation_qr\Service\InvitationQrService::guestName($d)) . ' ' .
          ($d['phone_number'] ?? '') . ' ' .
          ($d['email'] ?? '') . ' ' .
          ($d['last_reply_body'] ?? '')
        );
        return strpos($hay, $needle) !== FALSE;
      });
    }

    $confirmed = $declined = $pending = [];
    foreach ($submissions as $sub) {
      $d    = $sub->getData();
      $rsvp = $d['rsvp'] ?? '';
      if ($rsvp === 'yes')    $confirmed[] = $sub;
      elseif ($rsvp === 'no') $declined[]  = $sub;
      else                    $pending[]   = $sub;
    }

    // One batched query for the whole page, keyed by submission id — see
    // getReplyCounts() docblock for why this replaces rsvp_reply_count as
    // the source for both the "Replies" column and the History link gate.
    $replyCounts = $this->qrService->getReplyCounts(array_map(
      fn ($sub) => $sub->id(),
      $submissions
    ));

    $confirmed = $this->sortSubmissionsBy($confirmed, $sortKey, $sortOrder, $replyCounts);
    $declined  = $this->sortSubmissionsBy($declined,  $sortKey, $sortOrder, $replyCounts);
    $pending   = $this->sortSubmissionsBy($pending,   $sortKey, $sortOrder, $replyCounts);

    $total = count($submissions);
    $build = [];

    $build['back'] = [
      '#type'       => 'link',
      '#title'      => $this->t('← Back to Guest List'),
      '#url'        => Url::fromRoute('invitation_qr.submissions_list', ['node' => $node->id()]),
      '#attributes' => ['class' => ['iqr-back-link']],
    ];

    $build['search_form'] = $this->buildSearchForm(
      Url::fromRoute('invitation_qr.rsvp_dashboard', ['node' => $node->id()]),
      $search,
      $this->t('Search name, phone, email, message…')
    );

    $build['stats'] = [
      '#type'       => 'html_tag',
      '#tag'        => 'div',
      '#attributes' => ['class' => ['iqr-stats-bar']],
      'total'     => $this->statChip($this->t('Total'),       $total,              'gray'),
      'confirmed' => $this->statChip($this->t('✅ Confirmed'), count($confirmed),   'green'),
      'declined'  => $this->statChip($this->t('❌ Declined'),  count($declined),    'orange'),
      'pending'   => $this->statChip($this->t('⏳ No Reply'),  count($pending),     'blue'),
    ];

    if (!empty($pending)) {
      $build['reminder_action'] = [
        '#type'       => 'container',
        '#attributes' => ['class' => ['iqr-actions']],
        'btn' => [
          '#type'       => 'link',
          '#title'      => $this->t('📲 Send RSVP Reminder to @n non-responders', ['@n' => count($pending)]),
          '#url'        => Url::fromRoute('invitation_qr.send_rsvp_reminder', ['node' => $node->id()]),
          '#attributes' => ['class' => ['button', 'button--primary']],
        ],
      ];
    }

    $makeTable = function (array $subs, string $caption, int $element) use ($node, $request, $sortKey, $sortOrder, $pageSize, $replyCounts) {
      $tableTotal   = count($subs);
      $pagerManager = \Drupal::service('pager.manager');
      $pager        = $pagerManager->createPager($tableTotal, $pageSize, $element);
      $page         = $pager->getCurrentPage();
      $pageSubs     = array_slice($subs, $page * $pageSize, $pageSize);

      $rows = [];
      foreach ($pageSubs as $i => $sub) {
        $d       = $sub->getData();
        $ts      = $d['rsvp_time'] ?? NULL;
        $msgTs   = $d['last_reply_time'] ?? NULL;
        $msgBody = $d['last_reply_body'] ?? '';
        $phone   = $d['phone_number'] ?? '';
        $serial  = ($page * $pageSize) + $i + 1;

        // Real total-message count, not rsvp_reply_count — see
        // getReplyCounts() docblock. This is what actually drives whether
        // the History link below shows up.
        $replyCount = $replyCounts[$sub->id()] ?? 0;

        $actionLinks = [];
        if ($msgBody !== '' && $phone !== '') {
          $replyUrl = Url::fromRoute('invitation_qr.submissions_list', ['node' => $node->id()], [
            'query'     => ['reply_phone' => $phone, 'reply_sid' => $sub->id()],
            'fragment'  => 'iqr-adhoc-reply',
          ]);
          $actionLinks['reply'] = [
            '#type'       => 'link',
            '#title'      => $this->t('↩ Reply'),
            '#url'        => $replyUrl,
            '#attributes' => ['class' => ['button', 'button--small']],
          ];
        }
        // "History" only makes sense once there's more than one message —
        // with a single reply, the "Last Free-text Message" column already
        // shows the whole story.
        if ($replyCount > 1) {
          $actionLinks['history'] = [
            '#type'       => 'link',
            '#title'      => $this->t('🕘 History'),
            '#url'        => Url::fromRoute('invitation_qr.reply_history', ['node' => $node->id(), 'submission' => $sub->id()]),
            '#attributes' => ['class' => ['button', 'button--small']],
          ];
        }
        $replyCell = $actionLinks ? ['data' => ['#type' => 'container', '#attributes' => ['style' => 'display:flex;gap:.4rem;'] ] + $actionLinks] : '—';

        $rows[] = [
          $serial,
          (\Drupal\invitation_qr\Service\InvitationQrService::guestName($d) ?: '—'),
          $phone      ?: '—',
          $d['email'] ?? '—',
          $replyCount,
          $ts ? \Drupal::service('date.formatter')->format((int)$ts, 'short') : '—',
          $msgBody !== '' ? $msgBody : '—',
          $msgTs ? \Drupal::service('date.formatter')->format((int)$msgTs, 'short') : '—',
          $replyCell,
        ];
      }

      $header = [
        $this->t('#'),
        $this->rsvpSortLink($this->t('Name'), 'name', $sortKey, $sortOrder, $node, $request),
        $this->rsvpSortLink($this->t('Phone'), 'phone', $sortKey, $sortOrder, $node, $request),
        $this->rsvpSortLink($this->t('Email'), 'email', $sortKey, $sortOrder, $node, $request),
        $this->rsvpSortLink($this->t('Replies'), 'replies', $sortKey, $sortOrder, $node, $request),
        $this->rsvpSortLink($this->t('Last Reply'), 'rsvp_time', $sortKey, $sortOrder, $node, $request),
        $this->rsvpSortLink($this->t('Last Free-text Message'), 'message', $sortKey, $sortOrder, $node, $request),
        $this->rsvpSortLink($this->t('Message Time'), 'message_time', $sortKey, $sortOrder, $node, $request),
        $this->t('Action'),
      ];

      $pageCount     = (int) ceil($tableTotal / $pageSize);
      $captionSuffix = $pageCount > 1 ? ' — ' . $this->t('page @cur of @total', ['@cur' => $page + 1, '@total' => $pageCount]) : '';

      return [
        'table' => [
          '#type'       => 'container',
          '#attributes' => ['class' => ['iqr-table-scroll']],
          'inner' => [
            '#type'       => 'table',
            '#caption'    => $caption . $captionSuffix,
            '#header'     => $header,
            '#rows'       => $rows,
            '#empty'      => $this->t('None.'),
            '#attributes' => ['class' => ['iqr-submissions-table']],
          ],
        ],
        'pager' => [
          '#type'     => 'pager',
          '#element'  => $element,
          '#quantity' => 5,
        ],
      ];
    };

    $build['confirmed_table'] = $makeTable($confirmed, $this->t('✅ Confirmed (@n)', ['@n' => count($confirmed)]), 0);
    $build['declined_table']  = $makeTable($declined,  $this->t('❌ Declined (@n)',  ['@n' => count($declined)]), 1);
    $build['pending_table']   = $makeTable($pending,   $this->t('⏳ No Response (@n)', ['@n' => count($pending)]), 2);

    $build['#attached']['library'][] = 'invitation_qr/invitation-qr.admin';

    // Never let Dynamic/Internal Page Cache serve a stale copy — the free-text
    // replies and RSVP status behind this page are written via raw SQL
    // (see InvitationQrService::saveSubmissionField()) and change constantly
    // from an external webhook, outside of any normal cache-tag invalidation.
    $build['#cache'] = ['max-age' => 0];

    return $build;
  }

  /**
   * Shows a guest's full message thread — every inbound reply and every
   * outbound staff/ad-hoc message, oldest first — reached via the "🕘
   * History" link on the RSVP Dashboard once a guest has replied more than
   * once (a single reply is already fully visible in the dashboard table).
   */
  public function replyHistory(NodeInterface $node, WebformSubmissionInterface $submission): array {
    $data    = $submission->getData();
    $name    = \Drupal\invitation_qr\Service\InvitationQrService::guestName($data);
    $phone   = $data['phone_number'] ?? '';
    $history = $this->qrService->getReplyHistory($submission->id());

    $build = [];
    $build['back'] = [
      '#type'       => 'link',
      '#title'      => $this->t('← Back to RSVP Dashboard'),
      '#url'        => Url::fromRoute('invitation_qr.rsvp_dashboard', ['node' => $node->id()]),
      '#attributes' => ['class' => ['iqr-back-link']],
    ];

    $build['heading'] = [
      '#type'  => 'html_tag',
      '#tag'   => 'h3',
      '#value' => $this->t('Conversation with @name (@phone)', ['@name' => $name ?: $this->t('Unknown'), '@phone' => $phone ?: '—']),
    ];

    if (empty($history)) {
      // Sites upgraded from before per-message history existed will have a
      // reply count > 0 but no logged rows yet — fall back to the single
      // summary field so this page is never just blank.
      $lastBody = $data['last_reply_body'] ?? '';
      $lastTime = $data['last_reply_time'] ?? NULL;
      if ($lastBody !== '') {
        $history = [(object) [
          'direction' => 'in',
          'message'   => $lastBody,
          'created'   => $lastTime,
        ]];
        $build['note'] = [
          '#type'  => 'html_tag',
          '#tag'   => 'p',
          '#value' => $this->t('Only the most recent message was recorded before per-message history tracking was added — earlier replies from this guest were not kept.'),
        ];
      }
    }

    $items = [];
    foreach ($history as $row) {
      $isOut = ($row->direction === 'out');
      $when  = $row->created ? \Drupal::service('date.formatter')->format((int) $row->created, 'short') : '—';
      $items[] = [
        '#type'       => 'html_tag',
        '#tag'        => 'div',
        '#attributes' => ['class' => ['iqr-history-msg', $isOut ? 'iqr-history-msg--out' : 'iqr-history-msg--in']],
        'meta' => [
          '#type'  => 'html_tag',
          '#tag'   => 'div',
          '#attributes' => ['class' => ['iqr-history-meta']],
          '#value' => ($isOut ? $this->t('Staff · @when', ['@when' => $when]) : $this->t('Guest · @when', ['@when' => $when])),
        ],
        'body' => [
          '#type'  => 'html_tag',
          '#tag'   => 'div',
          '#attributes' => ['class' => ['iqr-history-body']],
          '#value' => Markup::create(nl2br(htmlspecialchars($row->message ?? '', ENT_QUOTES))),
        ],
      ];
    }

    $build['thread'] = [
      '#type'       => 'container',
      '#attributes' => ['class' => ['iqr-history-thread']],
    ] + $items;

    if (empty($items)) {
      $build['thread']['empty'] = [
        '#type'  => 'html_tag',
        '#tag'   => 'p',
        '#value' => $this->t('No messages recorded for this guest yet.'),
      ];
    }

    // Inline reply box right on the thread — staff can answer without
    // leaving this page. Posts to the same send_adhoc_twilio route the
    // Guest List's "Send to a specific number" box uses, with the phone and
    // submission ID already filled in (hidden), plus a flag that sends
    // staff back to this same History page afterwards instead of the Guest
    // List, so the new message shows up in the thread immediately.
    $sendAction = Url::fromRoute('invitation_qr.send_adhoc_twilio', ['node' => $node->id()]);
    $build['reply_form'] = [
      '#type'  => 'html_tag',
      '#tag'   => 'form',
      '#attributes' => ['method' => 'post', 'action' => $sendAction->toString(), 'class' => ['iqr-history-reply-form']],
      'token_field' => [
        '#type'  => 'html_tag',
        '#tag'   => 'input',
        '#attributes' => ['type' => 'hidden', 'name' => 'form_token', 'value' => \Drupal::csrfToken()->get('iqr-adhoc')],
      ],
      'phone_field' => [
        '#type'  => 'html_tag',
        '#tag'   => 'input',
        '#attributes' => ['type' => 'hidden', 'name' => 'adhoc_phone', 'value' => $phone],
      ],
      'sid_field' => [
        '#type'  => 'html_tag',
        '#tag'   => 'input',
        '#attributes' => ['type' => 'hidden', 'name' => 'adhoc_sid', 'value' => $submission->id()],
      ],
      'return_field' => [
        '#type'  => 'html_tag',
        '#tag'   => 'input',
        '#attributes' => ['type' => 'hidden', 'name' => 'adhoc_return', 'value' => 'history'],
      ],
      'message_wrap' => [
        '#type'  => 'html_tag',
        '#tag'   => 'textarea',
        '#value' => '',
        '#attributes' => [
          'name'        => 'adhoc_message',
          'rows'        => 3,
          'placeholder' => $this->t('Reply to @name…', ['@name' => $name ?: $phone]),
          'class'       => ['iqr-search-input'],
          'required'    => TRUE,
        ],
      ],
      'submit' => [
        '#type'  => 'html_tag',
        '#tag'   => 'button',
        '#attributes' => ['type' => 'submit', 'class' => ['button', 'button--primary']],
        '#value' => $this->t('Send'),
      ],
    ];

    $build['#attached']['library'][] = 'invitation_qr/invitation-qr.admin';
    $build['#cache'] = ['max-age' => 0];
    return $build;
  }

  public function sendRsvpReminder(NodeInterface $node): RedirectResponse {
    if ($blocked = $this->blockIfDownloadOnly($node)) return $blocked;
    $config      = $this->config('invitation_qr.settings');
    $submissions = $this->qrService->getSubmissionsForNode($node->id());
    $template    = $config->get('rsvp_reminder_message')
      ?: 'Hi @name, please reply YES or NO to confirm your attendance.';

    $sent = $skipped = 0;
    foreach ($submissions as $sub) {
      $data = $sub->getData();
      if (!empty($data['rsvp'])) { $skipped++; continue; }

      $fid     = $data['stamped_card_fid'] ?? NULL;
      $file    = $fid ? $this->entityTypeManager()->getStorage('file')->load($fid) : NULL;
      $cardUrl = $file ? $this->qrService->getAbsoluteFileUrl($file->getFileUri()) : '';
      $message = str_replace('@name', \Drupal\invitation_qr\Service\InvitationQrService::guestName($data), $template);

      $tempConfig = new class($config, $message) {
        private $cfg; private $msg;
        public function __construct($cfg, $msg) { $this->cfg = $cfg; $this->msg = $msg; }
        public function get($k) {
          return $k === 'twilio_message' ? $this->msg : $this->cfg->get($k);
        }
      };

      $ok = $this->qrService->sendViaTwilio(
        $data['phone_number'] ?? '',
        \Drupal\invitation_qr\Service\InvitationQrService::guestName($data),
        $cardUrl,
        $tempConfig
      );

      if ($ok) $sent++; else $skipped++;
    }

    $this->messenger()->addStatus(
      $this->t('RSVP reminders sent to @sent guests. @skipped skipped.', [
        '@sent'    => $sent,
        '@skipped' => $skipped,
      ])
    );
    return $this->redirect('invitation_qr.rsvp_dashboard', ['node' => $node->id()]);
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Downloads
  // ══════════════════════════════════════════════════════════════════════════

  public function downloadZip(NodeInterface $node): mixed {
    $submissions = $this->qrService->getSubmissionsForNode($node->id());
    try {
      $zipPath = $this->zipService->buildZip($node->id(), $submissions);
    }
    catch (\RuntimeException $e) {
      $this->messenger()->addError($e->getMessage());
      return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
    }
    if (!$zipPath) {
      $this->messenger()->addWarning($this->t('No stamped invitation cards are ready yet.'));
      return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
    }
    $filename = 'invitations_' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $node->label()) . '_' . date('Ymd') . '.zip';
    $response = new BinaryFileResponse($zipPath);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
    $response->headers->set('Content-Type', 'application/zip');
    $response->deleteFileAfterSend(TRUE);
    return $response;
  }

  public function downloadAccessZip(NodeInterface $node): mixed {
    $submissions = $this->qrService->getSubmissionsForNode($node->id());
    try {
      $zipPath = $this->zipService->buildAccessZip($node->id(), $submissions);
    }
    catch (\RuntimeException $e) {
      $this->messenger()->addError($e->getMessage());
      return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
    }
    if (!$zipPath) {
      $this->messenger()->addWarning($this->t('No stamped access cards are ready yet.'));
      return $this->redirect('invitation_qr.submissions_list', ['node' => $node->id()]);
    }
    $filename = 'access_cards_' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $node->label()) . '_' . date('Ymd') . '.zip';
    $response = new BinaryFileResponse($zipPath);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
    $response->headers->set('Content-Type', 'application/zip');
    $response->deleteFileAfterSend(TRUE);
    return $response;
  }

  public function downloadSingle(int $submission): mixed {
    $sub = $this->entityTypeManager()->getStorage('webform_submission')->load($submission);
    if (!$sub) throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();

    $data = $sub->getData();
    $fid  = $data['stamped_card_fid'] ?? NULL;
    if (!$fid) {
      $this->messenger()->addWarning($this->t('Invitation card not yet ready.'));
      return $this->redirect('invitation_qr.all_events');
    }

    $file = $this->entityTypeManager()->getStorage('file')->load($fid);
    if (!$file) throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();

    $realPath = \Drupal::service('file_system')->realpath($file->getFileUri());
    $name     = preg_replace('/[^A-Za-z0-9_\-]/', '_', (\Drupal\invitation_qr\Service\InvitationQrService::guestName($data) ?: 'guest'));
    $phone    = preg_replace('/[^0-9]/', '', $data['phone_number'] ?? $submission);

    $response = new BinaryFileResponse($realPath);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, "invitation_{$name}_{$phone}.png");
    $response->headers->set('Content-Type', 'image/png');
    return $response;
  }

  public function downloadAccessSingle(int $submission): mixed {
    $sub = $this->entityTypeManager()->getStorage('webform_submission')->load($submission);
    if (!$sub) throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();

    $data = $sub->getData();
    $fid  = $data['access_card_fid'] ?? NULL;
    // Fall back to the bare QR when there's no stamped access card — a
    // node with no access-card design still has a raw scannable QR saved.
    if (!$fid) {
      $fid = $data['qr_fid'] ?? NULL;
    }
    if (!$fid) {
      $this->messenger()->addWarning($this->t('Access card not yet ready.'));
      return $this->redirect('invitation_qr.all_events');
    }

    $file = $this->entityTypeManager()->getStorage('file')->load($fid);
    if (!$file) throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();

    $realPath = \Drupal::service('file_system')->realpath($file->getFileUri());
    $name     = preg_replace('/[^A-Za-z0-9_\-]/', '_', (\Drupal\invitation_qr\Service\InvitationQrService::guestName($data) ?: 'guest'));
    $phone    = preg_replace('/[^0-9]/', '', $data['phone_number'] ?? $submission);

    $response = new BinaryFileResponse($realPath);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, "access_{$name}_{$phone}.png");
    $response->headers->set('Content-Type', 'image/png');
    return $response;
  }

  // ══════════════════════════════════════════════════════════════════════════
  // CSV Download — exports filtered results
  // ══════════════════════════════════════════════════════════════════════════

  public function downloadCsv(NodeInterface $node, Request $request): StreamedResponse {
    $submissions = $this->qrService->getSubmissionsForNode($node->id());

    // Read filters from query string.
    $search          = trim($request->query->get('search', ''));
    $filterInvSent   = $request->query->get('inv_sent', '');
    $filterInvStatus = $request->query->get('inv_status', '');
    $filterAccSent   = $request->query->get('acc_sent', '');
    $filterAccStatus = $request->query->get('acc_status', '');
    $filterRsvp      = $request->query->get('rsvp_filter', '');

    $filterCheckin   = $request->query->get('checkin_filter', '');
    $sortOrder       = $request->query->get('sort_order', 'desc');

    // Sort submissions by created date.
    $submissionsArray = iterator_to_array($submissions);
    usort($submissionsArray, function ($a, $b) use ($sortOrder) {
      return $sortOrder === 'asc'
        ? $a->getCreatedTime() <=> $b->getCreatedTime()
        : $b->getCreatedTime() <=> $a->getCreatedTime();
    });
    $submissions = $submissionsArray;

    // Build filtered rows.
    $csvRows = [];
    foreach ($submissions as $submission) {
      $data = $submission->getData();
      $sid  = (int) $submission->id();
      $rsvp = $data['rsvp'] ?? '';

      // Apply text search.
      if ($search) {
        $hay = strtolower((\Drupal\invitation_qr\Service\InvitationQrService::guestName($data)).' '.($data['phone_number']??'').' '.($data['email']??''));
        if (strpos($hay, strtolower($search)) === FALSE) continue;
      }

      // Get states.
      $invState    = $this->qrService->getInvSendState($sid);
      $accessState = $this->qrService->getAccessSendState($sid);

      $db = \Drupal::database();
      $invDelivery = $db->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $sid)->condition('name', 'inv_delivery_status')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField() ?: '';

      $accessDelivery = $db->select('webform_submission_data', 'w')
        ->fields('w', ['value'])
        ->condition('sid', $sid)->condition('name', 'access_delivery_status')
        ->condition('property', '')->condition('delta', 0)
        ->execute()->fetchField() ?: '';

      // Apply filters.
      if ($filterInvSent !== '') {
        if ($filterInvSent === 'unsent' && $invState !== 'unsent') continue;
        if ($filterInvSent === 'yes'    && $invState !== 'sent')   continue;
        if ($filterInvSent === 'failed' && $invState !== 'failed') continue;
      }
      if ($filterInvStatus !== '') {
        if ($filterInvStatus === 'none' && $invDelivery !== '') continue;
        if ($filterInvStatus !== 'none' && $invDelivery !== $filterInvStatus) continue;
      }
      if ($filterAccSent !== '') {
        if ($filterAccSent === 'unsent' && $accessState !== 'unsent') continue;
        if ($filterAccSent === 'yes'    && $accessState !== 'sent')   continue;
        if ($filterAccSent === 'failed' && $accessState !== 'failed') continue;
      }
      if ($filterAccStatus !== '') {
        if ($filterAccStatus === 'none' && $accessDelivery !== '') continue;
        if ($filterAccStatus !== 'none' && $accessDelivery !== $filterAccStatus) continue;
      }
      if ($filterRsvp !== '') {
        if ($filterRsvp === 'pending' && !empty($rsvp)) continue;
        if ($filterRsvp !== 'pending' && $rsvp !== $filterRsvp) continue;
      }
      if ($filterCheckin !== '') {
        $isCheckedIn = $this->qrService->isCheckedIn($submission);
        if ($filterCheckin === 'yes' && !$isCheckedIn) continue;
        if ($filterCheckin === 'no'  &&  $isCheckedIn) continue;
      }

      $csvRows[] = [
        $sid,
        \Drupal\invitation_qr\Service\InvitationQrService::guestName($data),
        $data['phone_number'] ?? '',
        $data['email']        ?? '',
        $data['guest_token']  ?? '',
        $invState,
        $invDelivery   ?: 'none',
        $accessState,
        $accessDelivery ?: 'none',
        $rsvp          ?: 'pending',
        $this->qrService->isCheckedIn($submission) ? 'yes' : 'no',
        \Drupal::service('date.formatter')->format($submission->getCreatedTime(), 'custom', 'Y-m-d H:i:s'),
      ];
    }

    // Build filename with active filters.
    $parts = ['guests', preg_replace('/[^A-Za-z0-9]/', '_', $node->label())];
    if ($filterInvSent)   $parts[] = 'inv_' . $filterInvSent;
    if ($filterInvStatus) $parts[] = 'invstatus_' . $filterInvStatus;
    if ($filterAccSent)   $parts[] = 'acc_' . $filterAccSent;
    if ($filterAccStatus) $parts[] = 'accstatus_' . $filterAccStatus;
    if ($filterRsvp)      $parts[] = 'rsvp_' . $filterRsvp;
    if ($filterCheckin)   $parts[] = 'checkin_' . $filterCheckin;
    if ($sortOrder === 'asc') $parts[] = 'oldest_first';
    if ($search)          $parts[] = 'search_' . preg_replace('/[^A-Za-z0-9]/', '_', $search);
    $parts[] = date('Ymd_His');
    $filename = implode('_', $parts) . '.csv';

    $headers = [
      'SID', 'Name', 'Phone', 'Email', 'Token',
      'Inv. Sent', 'Inv. Status',
      'Access Sent', 'Access Status',
      'RSVP', 'Checked In', 'Submitted',
    ];

    $response = new StreamedResponse(function () use ($headers, $csvRows) {
      $handle = fopen('php://output', 'w');
      // UTF-8 BOM so Excel opens correctly.
      fwrite($handle, "\xEF\xBB\xBF");
      fputcsv($handle, $headers);
      foreach ($csvRows as $row) {
        fputcsv($handle, $row);
      }
      fclose($handle);
    });

    $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
    $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
    $response->headers->set('Cache-Control', 'no-cache, no-store, must-revalidate');

    return $response;
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Helpers
  // ══════════════════════════════════════════════════════════════════════════

  /**
   * Returns an HTML badge for a Twilio delivery status string.
   */
  protected function deliveryStatusBadge(string $status): string {
    return match($status) {
      'delivered'   => '<span class="iqr-delivered">✅ Delivered</span>',
      'read'        => '<span class="iqr-delivered">👁 Read</span>',
      'sent'        => '<span class="iqr-sent">📤 Sent</span>',
      'queued'      => '<span class="iqr-sending">⏳ Queued</span>',
      'failed'      => '<span class="iqr-failed">❌ Failed</span>',
      'undelivered' => '<span class="iqr-failed">⚠️ Undelivered</span>',
      default       => '<span class="iqr-pending">—</span>',
    };
  }

  /**
   * Processes up to $batchSize items from the stamping queue per call.
   * Returns number of items actually processed.
   * Safe to call from HTTP requests — will not exhaust PHP timeout.
   */
  protected function processQueueInBatches(int $batchSize = 10): int {
    $queue     = \Drupal::queue(InvitationQrService::QUEUE_NAME);
    $worker    = \Drupal::service('plugin.manager.queue_worker')
      ->createInstance(InvitationQrService::QUEUE_NAME);
    $processed = 0;

    while ($processed < $batchSize && ($item = $queue->claimItem())) {
      try {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
        $processed++;
      }
      catch (\Exception $e) {
        $queue->releaseItem($item);
        \Drupal::logger('invitation_qr')->error(
          'Stamping queue item failed: @msg', ['@msg' => $e->getMessage()]
        );
        // Count as processed to avoid infinite loop on permanent failures.
        $processed++;
      }
    }

    return $processed;
  }

  protected function processQueueNow(): void {
    $queue  = \Drupal::queue(InvitationQrService::QUEUE_NAME);
    $worker = \Drupal::service('plugin.manager.queue_worker')
      ->createInstance(InvitationQrService::QUEUE_NAME);

    while ($item = $queue->claimItem()) {
      try {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
      }
      catch (\Exception $e) {
        $queue->releaseItem($item);
        \Drupal::logger('invitation_qr')->error('Queue item failed: @msg', ['@msg' => $e->getMessage()]);
      }
    }
  }

  /**
   * Immediately drain the send queue — called after every UI button press.
   *
   * This processes only the items that were just queued by the current request.
   * Because queueInvitationSend / queueAccessCardSend are idempotent, a double
   * click or page reload will not add a second item — so this loop runs exactly
   * once per legitimate send action.
   */
  /**
   * @param int $batchSize 0 drains the entire queue (single-send buttons).
   * @param bool $unattended TRUE when called from the Auto-Resume endpoint
   *   (cronSend()) rather than a logged-in admin clicking a button — skips
   *   the messenger() warning, since there's no one there to see it.
   */
  protected function processSendQueueNow(int $batchSize = 0, bool $unattended = FALSE): int {
    $queue  = \Drupal::queue(InvitationQrService::SEND_QUEUE_NAME);
    $worker = \Drupal::service('plugin.manager.queue_worker')
      ->createInstance(InvitationQrService::SEND_QUEUE_NAME);
    $processed = 0;

    // If batchSize is 0 drain entire queue (used by single send buttons).
    // If batchSize > 0 process only that many items (used by batch send buttons).
    while (($batchSize === 0 || $processed < $batchSize) && ($item = $queue->claimItem())) {
      try {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
        $processed++;
      }
      catch (\Drupal\Core\Queue\SuspendQueueException $e) {
        // Daily WhatsApp sending-rate limit reached — stop this run entirely
        // rather than burning through the rest of the queue. Nothing is
        // marked as failed; remaining guests (including this one) stay
        // safely queued. They do NOT send themselves in the background
        // unless the Auto-Resume URL is configured (Settings → Auto-Resume)
        // — otherwise the next actual click of Send picks up where this
        // left off, any time after the 24h window has room again.
        $queue->releaseItem($item);
        \Drupal::logger('invitation_qr')->info('Send queue paused — daily WhatsApp sending limit reached for now.');
        if (!$unattended) {
          $this->messenger()->addWarning($this->t(
            'Daily WhatsApp sending limit reached for now — the remaining guests are still safely queued. Click Send again later to continue, or set up the Auto-Resume URL in Settings so this finishes without you needing to come back.'
          ));
        }
        break;
      }
      catch (\Exception $e) {
        $queue->releaseItem($item);
        \Drupal::logger('invitation_qr')->error(
          'Send queue item failed (sid=@sid type=@type): @msg',
          [
            '@sid'  => $item->data['sid'] ?? '?',
            '@type' => $item->data['type'] ?? '?',
            '@msg'  => $e->getMessage(),
          ]
        );
        $processed++;
      }
    }

    return $processed;
  }

  // ══════════════════════════════════════════════════════════════════════════
  // Auto-Resume (unattended sending)
  // ══════════════════════════════════════════════════════════════════════════

  /**
   * Public, key-protected endpoint a scheduled task can hit periodically
   * (every few hours) to advance pending sends without anyone clicking
   * "Send" in the UI. Safe to call as often as you like — if there's
   * nothing queued, or the daily limit is currently maxed, it's a no-op.
   *
   * Not a Drupal cron hook on purpose: this module's queue processing is
   * deliberately click-triggered only, to avoid silently re-sending to
   * failed/invalid numbers in the background. This endpoint only ever
   * advances a batch that a human already started via "Send All" — it
   * can't create new work on its own.
   */
  public function cronSend(Request $request): JsonResponse {
    $config      = $this->config('invitation_qr.settings');
    $expectedKey = trim((string) ($config->get('send_cron_key') ?: ''));
    $givenKey    = trim((string) $request->query->get('key', ''));

    if ($expectedKey === '' || $givenKey === '' || !hash_equals($expectedKey, $givenKey)) {
      return new JsonResponse(['error' => 'Invalid or missing key.'], 403);
    }

    $queue  = \Drupal::queue(InvitationQrService::SEND_QUEUE_NAME);
    $before = $queue->numberOfItems();

    if ($before === 0) {
      return new JsonResponse(['status' => 'idle', 'remaining' => 0]);
    }

    // Generous batch — this runs unattended, not from an impatient click.
    $processed = $this->processSendQueueNow(200, TRUE);
    $after     = $queue->numberOfItems();

    $completed = [];
    if ($after === 0) {
      // The shared send queue just fully drained. Close out and notify
      // every campaign currently registered as active. This assumes one
      // campaign runs at a time, which matches how "Send All" is actually
      // used here — if two events' sends happen to overlap, both would be
      // reported complete together rather than individually timed.
      foreach ($this->qrService->getActiveSendBatches() as $batch) {
        $nodeId = (int) ($batch['node_id'] ?? 0);
        $type   = (string) ($batch['type'] ?? '');
        if (!$nodeId || !$type) {
          continue;
        }

        $stateKey = $type === 'access'
          ? 'invitation_qr.send_access_total_' . $nodeId
          : 'invitation_qr.send_inv_total_' . $nodeId;
        \Drupal::state()->delete($stateKey);
        if ($type === 'access') {
          \Drupal::state()->delete('invitation_qr.send_access_done_' . $nodeId);
          \Drupal::state()->delete('invitation_qr.send_access_total_' . $nodeId . '_declined');
        }
        $this->qrService->clearActiveSendBatch($nodeId, $type);

        $node = $this->entityTypeManager()->getStorage('node')->load($nodeId);
        $this->qrService->notifySendCampaignComplete($node, $type, (int) ($batch['total'] ?? 0));
        $completed[] = ['node_id' => $nodeId, 'type' => $type];
      }
    }

    return new JsonResponse([
      'status'    => $after === 0 ? 'completed' : 'in_progress',
      'before'    => $before,
      'after'     => $after,
      'processed' => $processed,
      'completed' => $completed,
    ]);
  }

  protected function buildFilterSelect(string $name, $label, array $options, ?string $selected): array {
    $selected = $selected ?? '';
    $optionsHtml = '';
    foreach ($options as $value => $text) {
      $isSelected  = ((string) $value === $selected) ? ' selected="selected"' : '';
      $escapedVal  = htmlspecialchars((string) $value, ENT_QUOTES);
      $escapedText = htmlspecialchars((string) $text,  ENT_QUOTES);
      $optionsHtml .= '<option value="' . $escapedVal . '"' . $isSelected . '>' . $escapedText . '</option>';
    }
    $escapedName  = htmlspecialchars($name, ENT_QUOTES);
    $escapedLabel = htmlspecialchars((string) $label, ENT_QUOTES);
    return [
      '#markup' => Markup::create(
        '<label class="iqr-filter-label">'
        . $escapedLabel
        . '<select name="' . $escapedName . '" class="iqr-filter-select">'
        . $optionsHtml
        . '</select></label>'
      ),
    ];
  }

  protected function buildSearchForm(Url $action, string $current, $placeholder): array {
    return [
      '#type'  => 'container',
      '#attributes' => ['class' => ['iqr-search-wrap']],
      'form' => [
        '#type'  => 'html_tag',
        '#tag'   => 'form',
        '#attributes' => ['method' => 'get', 'action' => $action->toString()],
        'input' => [
          '#type'  => 'html_tag',
          '#tag'   => 'input',
          '#attributes' => ['type'=>'text','name'=>'search','value'=>$current,'placeholder'=>$placeholder,'class'=>['iqr-search-input']],
        ],
        'submit' => [
          '#type'  => 'html_tag',
          '#tag'   => 'input',
          '#attributes' => ['type'=>'submit','value'=>$this->t('Search'),'class'=>['button']],
        ],
        'clear' => $current ? [
          '#type'  => 'html_tag',
          '#tag'   => 'a',
          '#attributes' => ['href' => $action->toString(), 'class' => ['button']],
          '#value' => $this->t('Clear'),
        ] : [],
      ],
    ];
  }

  protected function buildAdhocForm(NodeInterface $node): array {
    $action = Url::fromRoute('invitation_qr.send_adhoc_twilio', ['node' => $node->id()]);

    // Pre-fill from a "↩ Reply" link (e.g. from the RSVP Dashboard's free-text
    // message column) so staff don't have to copy/paste the phone number.
    $request     = \Drupal::request();
    $replyPhone  = trim((string) $request->query->get('reply_phone', ''));
    $replySid    = trim((string) $request->query->get('reply_sid', ''));
    $hasPrefill  = $replyPhone !== '';

    return [
      '#type'  => 'details',
      '#title' => $this->t('📲 Send to a specific number'),
      '#open'  => $hasPrefill,
      '#attributes' => ['class' => ['iqr-adhoc-wrap']] + ($hasPrefill ? ['id' => 'iqr-adhoc-reply'] : []),
      'form' => [
        '#type'  => 'html_tag',
        '#tag'   => 'form',
        '#attributes' => ['method' => 'post', 'action' => $action->toString(), 'class' => ['iqr-adhoc-form']],
        'token_field' => [
          '#type'  => 'html_tag',
          '#tag'   => 'input',
          '#attributes' => ['type'=>'hidden','name'=>'form_token','value'=>\Drupal::csrfToken()->get('iqr-adhoc')],
        ],
        'phone_wrap' => [
          '#type'  => 'html_tag',
          '#tag'   => 'label',
          '#value' => $this->t('Phone number (with country code e.g. +2348012345678)'),
          'input'  => [
            '#type'  => 'html_tag',
            '#tag'   => 'input',
            '#attributes' => ['type'=>'tel','name'=>'adhoc_phone','value'=>$replyPhone,'placeholder'=>'+2348012345678','class'=>['iqr-search-input'],'required'=>TRUE],
          ],
        ],
        'sid_wrap' => [
          '#type'  => 'html_tag',
          '#tag'   => 'label',
          '#value' => $this->t('Attach card from guest (submission ID, optional)'),
          'input'  => [
            '#type'  => 'html_tag',
            '#tag'   => 'input',
            '#attributes' => ['type'=>'number','name'=>'adhoc_sid','value'=>$replySid,'placeholder'=>$this->t('e.g. 46922'),'class'=>['iqr-search-input']],
          ],
        ],
        'message_wrap' => [
          '#type'  => 'html_tag',
          '#tag'   => 'label',
          '#value' => $this->t('Custom message (optional — leave blank to send the default invitation/access-card template instead)'),
          'input'  => [
            '#type'  => 'html_tag',
            '#tag'   => 'textarea',
            '#attributes' => ['name'=>'adhoc_message','rows'=>3,'placeholder'=>$this->t('e.g. Hi, you are eligible — please go ahead and submit your poem.'),'class'=>['iqr-search-input']],
          ],
        ],
        'submit' => [
          '#type'  => 'html_tag',
          '#tag'   => 'button',
          '#attributes' => ['type'=>'submit','class'=>['button','button--primary']],
          '#value' => $this->t('Send Message'),
        ],
      ],
    ];
  }

  protected function statChip($label, int $value, string $color): array {
    return [
      '#type'  => 'html_tag',
      '#tag'   => 'div',
      '#attributes' => ['class' => ['iqr-stat-chip', 'iqr-stat-chip--' . $color]],
      'value' => ['#type'=>'html_tag','#tag'=>'strong','#value'=>$value],
      'label' => ['#type'=>'html_tag','#tag'=>'span','#value'=>$label],
    ];
  }

}
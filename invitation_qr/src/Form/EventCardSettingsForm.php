<?php

namespace Drupal\invitation_qr\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\invitation_qr\Service\InvitationQrService;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Per-event card settings: download-only mode and name on the access card.
 *
 * Saved per Invitation node in State (see InvitationQrService::
 * getEventSettings()). An event that has never been saved here uses the
 * defaults — the original WhatsApp workflow with a QR-only access card.
 */
class EventCardSettingsForm extends FormBase {

  protected InvitationQrService $qrService;

  public function __construct(InvitationQrService $qrService) {
    $this->qrService = $qrService;
  }

  public static function create(ContainerInterface $container): static {
    return new static($container->get('invitation_qr.qr_service'));
  }

  public function getFormId(): string {
    return 'invitation_qr_event_card_settings_form';
  }

  public function title(NodeInterface $node): string {
    return (string) $this->t('Event Card Settings — @title', ['@title' => $node->label()]);
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    $form_state->set('nid', (int) $node->id());
    $s      = $this->qrService->getEventSettings((int) $node->id());
    $config = $this->config('invitation_qr.settings');

    $form['back'] = [
      '#type'  => 'link',
      '#title' => $this->t('← Back to Guest List'),
      '#url'   => Url::fromRoute('invitation_qr.submissions_list', ['node' => $node->id()]),
      '#attributes' => ['class' => ['iqr-back-link']],
    ];

    // ── Delivery ─────────────────────────────────────────────────────────────
    $form['delivery'] = ['#type' => 'details', '#title' => $this->t('Delivery'), '#open' => TRUE];
    $form['delivery']['download_only'] = [
      '#type'          => 'checkbox',
      '#title'         => $this->t('Download only — never send anything to WhatsApp/Twilio for this event'),
      '#default_value' => $s['download_only'],
      '#description'   => $this->t('Cards are still stamped as usual and can be downloaded one by one or as a ZIP. All send buttons are hidden, auto-send is skipped, and any queued sends for this event are dropped. Leave unticked for the normal WhatsApp workflow.'),
    ];

    // ── Registration webforms ───────────────────────────────────────────────
    $primary = $this->qrService->webformIdForNode($node);
    $form['webforms'] = ['#type' => 'details', '#title' => $this->t('Registration Webforms'), '#open' => !empty($s['extra_webforms'])];
    $form['webforms']['primary'] = [
      '#markup' => '<p>' . $this->t('Main webform: <strong>@w</strong> (from the event itself). Only <em>physical</em> participants (participation_type = physical, or blank) get QR codes; virtual ones are counted but excluded.', ['@w' => $primary]) . '</p>',
    ];
    $webformOptions = [];
    foreach (\Drupal\webform\Entity\Webform::loadMultiple() as $wid => $wf) {
      if ($wid !== $primary) {
        $webformOptions[$wid] = $wf->label() . ' (' . $wid . ')';
      }
    }
    asort($webformOptions);
    $form['webforms']['extra_webforms'] = [
      '#type'          => 'select',
      '#multiple'      => TRUE,
      '#size'          => 8,
      '#title'         => $this->t('Also include ALL registrations from these webforms'),
      '#options'       => $webformOptions,
      '#default_value' => (array) $s['extra_webforms'],
      '#description'   => $this->t('For events with extra physical forms, e.g. a second online form or a manual-upload form. Every submission of a selected webform counts as a guest of this event. Hold Ctrl/Cmd to select several. A webform can belong to only one event.'),
    ];

    // ── Name on access card ─────────────────────────────────────────────────
    $form['name'] = ['#type' => 'details', '#title' => $this->t('Name on Access Card'), '#open' => TRUE];
    $form['name']['access_name_enabled'] = [
      '#type'          => 'checkbox',
      '#title'         => $this->t('Print the guest name on the access card (with the QR code)'),
      '#default_value' => $s['access_name_enabled'],
    ];

    $visible = ['visible' => [':input[name="access_name_enabled"]' => ['checked' => TRUE]]];
    // Fields of THIS node's webform (event nodes have their own).
    $fieldOptions = $this->webformFieldOptions($this->qrService->webformIdForNode($node));

    $form['name']['wrap'] = ['#type' => 'container', '#states' => $visible];
    $w = &$form['name']['wrap'];

    $w['name_source'] = [
      '#type'    => 'radios',
      '#title'   => $this->t('Where do the two lines come from?'),
      '#options' => [
        'split'  => $this->t('One field, split over two lines (at a "|" if typed, otherwise at the space nearest the middle)'),
        'fields' => $this->t('Two separate fields — line 1 and line 2'),
      ],
      '#default_value' => $s['name_source'],
    ];
    $w['split_mode'] = [
      '#type'    => 'radios',
      '#title'   => $this->t('How to split'),
      '#options' => [
        'surname'  => $this->t('Last word on line 2 — "Dr Dasfwang" / "Data"'),
        'balanced' => $this->t('Balanced — break at the space nearest the middle'),
      ],
      '#default_value' => $s['split_mode'],
      '#description'   => $this->t('Either way, typing a "|" in the name (e.g. "Prof Ngozi | Okonjo-Iweala") splits exactly there.'),
      '#states' => ['visible' => [':input[name="name_source"]' => ['value' => 'split']]],
    ];
    $w['line1_field'] = $this->fieldElement($this->t('Line 1 field (or the field to split)'), (string) $s['line1_field'], $fieldOptions, TRUE);
    $w['line2_field'] = $this->fieldElement($this->t('Line 2 field'), $s['line2_field'], $fieldOptions, FALSE)
      + ['#states' => ['visible' => [':input[name="name_source"]' => ['value' => 'fields']]]];
    $w['uppercase'] = [
      '#type' => 'checkbox', '#title' => $this->t('Print in CAPITALS'),
      '#default_value' => $s['uppercase'],
    ];

    $w['look'] = ['#type' => 'fieldset', '#title' => $this->t('Position & look')];
    $w['look']['position'] = [
      '#type'    => 'select',
      '#title'   => $this->t('Anchor'),
      '#options' => [
        'top-left' => 'Top Left', 'top-center' => 'Top Center', 'top-right' => 'Top Right',
        'middle-left' => 'Middle Left', 'center' => 'Center', 'middle-right' => 'Middle Right',
        'bottom-left' => 'Bottom Left', 'bottom-center' => 'Bottom Center', 'bottom-right' => 'Bottom Right',
      ],
      '#default_value' => $s['position'],
      '#description'   => $this->t('Both lines are aligned to this anchor, then nudged by the offsets.'),
    ];
    $w['look']['offsets'] = ['#type' => 'container', '#attributes' => ['style' => 'display:flex;gap:1rem;flex-wrap:wrap']];
    $w['look']['offsets']['offset_x'] = ['#type' => 'number', '#title' => $this->t('X offset (px)'), '#default_value' => $s['offset_x'], '#description' => $this->t('+ moves right')];
    $w['look']['offsets']['offset_y'] = ['#type' => 'number', '#title' => $this->t('Y offset (px)'), '#default_value' => $s['offset_y'], '#description' => $this->t('+ moves down')];

    $w['look']['common'] = ['#type' => 'container', '#attributes' => ['style' => 'display:flex;gap:1rem;flex-wrap:wrap;align-items:flex-end']];
    $w['look']['common']['max_width_pct'] = ['#type' => 'number', '#title' => $this->t('Max line width (% of card)'), '#default_value' => $s['max_width_pct'], '#min' => 10, '#max' => 100];
    $w['look']['common']['line_spacing']  = ['#type' => 'number', '#title' => $this->t('Line spacing'), '#default_value' => $s['line_spacing'], '#min' => 0.8, '#max' => 3, '#step' => 0.05];
    $w['look']['common']['shadow']        = ['#type' => 'checkbox', '#title' => $this->t('Soft shadow'), '#default_value' => $s['shadow']];

    $resolved1 = $this->qrService->resolveAccessFontPath($s, $config);
    $resolved2 = $this->qrService->resolveAccessLine2FontPath($s);
    $none      = $this->t('GD built-in font (no TTF found)');

    $w['line1'] = ['#type' => 'fieldset', '#title' => $this->t('Line 1 (e.g. "Dr Dasfwang")')];
    $w['line1']['row'] = ['#type' => 'container', '#attributes' => ['style' => 'display:flex;gap:1rem;flex-wrap:wrap;align-items:flex-end']];
    $w['line1']['row']['font_size']     = ['#type' => 'number', '#title' => $this->t('Font size (pt)'), '#default_value' => $s['font_size'], '#min' => 6, '#max' => 400];
    $w['line1']['row']['min_font_size'] = ['#type' => 'number', '#title' => $this->t('Smallest size for long names (pt)'), '#default_value' => $s['min_font_size'], '#min' => 6, '#max' => 400];
    $w['line1']['row']['color']         = ['#type' => 'color', '#title' => $this->t('Colour'), '#default_value' => $s['color']];
    $w['line1']['font_path'] = [
      '#type' => 'textfield', '#title' => $this->t('TTF font file (absolute path, optional)'),
      '#default_value' => $s['font_path'],
      '#description'   => $this->t('Blank = bundled Source Sans 3 Bold. Using: @f', ['@f' => $resolved1 ?: $none]),
    ];

    $w['line2'] = ['#type' => 'fieldset', '#title' => $this->t('Line 2 (e.g. "Data")')];
    $w['line2']['row'] = ['#type' => 'container', '#attributes' => ['style' => 'display:flex;gap:1rem;flex-wrap:wrap;align-items:flex-end']];
    $w['line2']['row']['line2_size_pct'] = ['#type' => 'number', '#title' => $this->t('Size (% of line 1)'), '#default_value' => $s['line2_size_pct'], '#min' => 20, '#max' => 200];
    $w['line2']['row']['line2_same_color'] = ['#type' => 'checkbox', '#title' => $this->t('Same colour as line 1'), '#default_value' => trim((string) $s['line2_color']) === ''];
    $w['line2']['row']['line2_color'] = [
      '#type' => 'color', '#title' => $this->t('Colour'),
      '#default_value' => $s['line2_color'] ?: $s['color'],
      '#states' => ['visible' => [':input[name="line2_same_color"]' => ['checked' => FALSE]]],
    ];
    $w['line2']['line2_font_path'] = [
      '#type' => 'textfield', '#title' => $this->t('TTF font file (absolute path, optional)'),
      '#default_value' => $s['line2_font_path'],
      '#description'   => $this->t('Blank = bundled Source Sans 3 Regular. Using: @f', ['@f' => $resolved2 ?: $none]),
    ];

    unset($w);

    // ── QR placement (optional override) ───────────────────────────────────
    $form['qr'] = ['#type' => 'details', '#title' => $this->t('QR Code Placement (this event only)'), '#open' => (bool) $s['qr_override']];
    $form['qr']['qr_override'] = [
      '#type'          => 'checkbox',
      '#title'         => $this->t('Use a different QR position/size for this event'),
      '#default_value' => $s['qr_override'],
      '#description'   => $this->t('Off = the global QR settings (@pos, @size px). Other events are never affected.', [
        '@pos'  => $config->get('qr_position') ?: 'bottom-right',
        '@size' => (int) ($config->get('qr_size') ?: 150),
      ]),
    ];
    $form['qr']['wrap'] = ['#type' => 'container', '#states' => ['visible' => [':input[name="qr_override"]' => ['checked' => TRUE]]], '#attributes' => ['style' => 'display:flex;gap:1rem;flex-wrap:wrap;align-items:flex-end']];
    $form['qr']['wrap']['qr_position'] = [
      '#type' => 'select', '#title' => $this->t('Anchor'),
      '#options' => ['top-left' => 'Top Left', 'top-right' => 'Top Right', 'bottom-left' => 'Bottom Left', 'bottom-right' => 'Bottom Right', 'center' => 'Center'],
      '#default_value' => $s['qr_position'],
    ];
    $form['qr']['wrap']['qr_size']     = ['#type' => 'number', '#title' => $this->t('Size (px)'), '#default_value' => $s['qr_size'], '#min' => 50, '#max' => 2000];
    $form['qr']['wrap']['qr_margin']   = ['#type' => 'number', '#title' => $this->t('Margin (px)'), '#default_value' => $s['qr_margin'], '#min' => 0];
    $form['qr']['wrap']['qr_offset_x'] = ['#type' => 'number', '#title' => $this->t('X offset (px)'), '#default_value' => $s['qr_offset_x']];
    $form['qr']['wrap']['qr_offset_y'] = ['#type' => 'number', '#title' => $this->t('Y offset (px)'), '#default_value' => $s['qr_offset_y']];

    // ── Preview ─────────────────────────────────────────────────────────────
    $previewUrl = Url::fromRoute('invitation_qr.access_card_preview', ['node' => $node->id()], ['query' => ['t' => time()]])->toString();
    $form['preview'] = ['#type' => 'details', '#title' => $this->t('Preview (saved settings)'), '#open' => TRUE];
    $form['preview']['img'] = [
      '#markup' => '<p>' . $this->t('Uses the first guest on this event (or a sample name) and a sample QR. Nothing is saved.') . '</p>'
        . '<img src="' . $previewUrl . '" alt="' . $this->t('Access card preview') . '" style="max-width:100%;max-height:600px;border:1px solid #ccc">',
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Save & refresh preview'), '#button_type' => 'primary'];

    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $nid = (int) $form_state->get('nid');
    $map = $this->qrService->webformEventMap();
    foreach (array_keys(array_filter((array) $form_state->getValue('extra_webforms'))) as $wid) {
      $other = (int) ($map[$wid] ?? 0);
      if ($other && $other !== $nid) {
        $otherNode = \Drupal::entityTypeManager()->getStorage('node')->load($other);
        $form_state->setErrorByName('extra_webforms', $this->t('Webform @w is already attached to "@e". Remove it there first.', [
          '@w' => $wid,
          '@e' => $otherNode ? $otherNode->label() : ('node ' . $other),
        ]));
      }
    }

    foreach (['font_path', 'line2_font_path'] as $key) {
      $font = trim((string) $form_state->getValue($key));
      if ($font !== '' && !is_file($font)) {
        $form_state->setErrorByName($key, $this->t('Font file not found: @f', ['@f' => $font]));
      }
    }
    if ((int) $form_state->getValue('min_font_size') > (int) $form_state->getValue('font_size')) {
      $form_state->setErrorByName('min_font_size', $this->t('The smallest size cannot be bigger than the font size.'));
    }
    if ($form_state->getValue('access_name_enabled') && $form_state->getValue('name_source') === 'fields'
      && trim((string) $form_state->getValue('line2_field')) === '') {
      $form_state->setErrorByName('line2_field', $this->t('Choose a field for line 2, or switch to "One field, split over two lines".'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $nid    = (int) $form_state->get('nid');
    $before = $this->qrService->getEventSettings($nid);
    $v      = $form_state->getValues();

    $settings = [
      'download_only'       => (bool) $v['download_only'],
      'access_name_enabled' => (bool) $v['access_name_enabled'],
      'name_source'         => $v['name_source'] === 'fields' ? 'fields' : 'split',
      'split_mode'          => $v['split_mode'] === 'balanced' ? 'balanced' : 'surname',
      'line1_field'         => trim((string) $v['line1_field']),
      'line2_field'         => trim((string) $v['line2_field']),
      'uppercase'           => (bool) $v['uppercase'],
      'font_path'           => trim((string) $v['font_path']),
      'font_size'           => (int) $v['font_size'],
      'min_font_size'       => (int) $v['min_font_size'],
      'line_spacing'        => (float) $v['line_spacing'],
      'line2_font_path'     => trim((string) $v['line2_font_path']),
      'line2_size_pct'      => (int) $v['line2_size_pct'],
      'line2_color'         => !empty($v['line2_same_color']) ? '' : (string) $v['line2_color'],
      'qr_override'         => (bool) $v['qr_override'],
      'qr_position'         => (string) $v['qr_position'],
      'qr_size'             => (int) $v['qr_size'],
      'qr_margin'           => (int) $v['qr_margin'],
      'qr_offset_x'         => (int) $v['qr_offset_x'],
      'qr_offset_y'         => (int) $v['qr_offset_y'],
      'extra_webforms'      => array_values(array_map('strval', array_keys(array_filter((array) ($v['extra_webforms'] ?? []))))),
      'max_width_pct'       => (int) $v['max_width_pct'],
      'color'               => (string) $v['color'],
      'shadow'              => (bool) $v['shadow'],
      'position'            => (string) $v['position'],
      'offset_x'            => (int) $v['offset_x'],
      'offset_y'            => (int) $v['offset_y'],
    ];
    $this->qrService->saveEventSettings($nid, $settings);
    $this->qrService->setExtraWebformsForNode($nid, $settings['extra_webforms']);
    if ($settings['extra_webforms'] != (array) $before['extra_webforms']) {
      $this->messenger()->addStatus($this->t('Registration webforms updated. Use "⚙ Process Unstamped Access Cards" on the Guest List to generate cards for the newly included registrants.'));
    }
    $this->messenger()->addStatus($this->t('Event card settings saved.'));

    // Existing stamped access cards don't change by themselves — point the
    // admin at Re-stamp when anything that affects the card image changed.
    $cardKeys = array_diff(array_keys($settings), ['download_only', 'extra_webforms']);
    $changed  = FALSE;
    foreach ($cardKeys as $k) {
      if ($before[$k] != $settings[$k]) { $changed = TRUE; break; }
    }
    if ($changed) {
      $this->messenger()->addWarning($this->t('Access cards already stamped still use the old layout. When the preview looks right, click "🔁 Re-stamp Access Cards" on the <a href=":url">Guest List</a>.', [
        ':url' => Url::fromRoute('invitation_qr.submissions_list', ['node' => $nid])->toString(),
      ]));
    }
  }

  /**
   * Webform element keys => titles, for the field pickers.
   */
  protected function webformFieldOptions(string $webformId): array {
    $options = [];
    if ($webformId && class_exists('\Drupal\webform\Entity\Webform')) {
      $webform = \Drupal\webform\Entity\Webform::load($webformId);
      if ($webform) {
        foreach ($webform->getElementsInitializedFlattenedAndHasValue() as $key => $el) {
          $title = (string) ($el['#title'] ?? $key);
          $options[$key] = $title . ' (' . $key . ')';
        }
      }
    }
    return $options;
  }

  protected function fieldElement($title, string $default, array $options, bool $required): array {
    // Line 1 / split source: '' means "the guest name" — custom_name on
    // event webforms, name on the invitation webform.
    if ($required) {
      if ($default === 'name' || $default === 'custom_name') {
        $default = '';
      }
      unset($options['name'], $options['custom_name']);
      $options = ['' => (string) $this->t('Guest name (custom_name, else name)')] + $options;
    }
    if (!empty($options)) {
      if ($default !== '' && !isset($options[$default])) {
        $options[$default] = $default . ' ' . $this->t('(not on webform)');
      }
      $el = [
        '#type'          => 'select',
        '#title'         => $title,
        '#options'       => $options,
        '#default_value' => $default,
      ];
      if (!$required) {
        $el['#empty_option'] = $this->t('— None —');
      }
      return $el;
    }
    return [
      '#type'          => 'textfield',
      '#title'         => $title,
      '#default_value' => $default,
      '#description'   => $this->t('Webform element key, e.g. name'),
    ];
  }

}

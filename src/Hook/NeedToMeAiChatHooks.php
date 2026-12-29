<?php

namespace Drupal\needtome_ai_chat\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\State\StateInterface;
use Drupal\needtome_ai_chat\Common\ChatRegistry;
use Drupal\needtome_ai_chat\Common\WidgetTag;
use Drupal\needtome_ai_chat\DrupalHost;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Runtime hook implementations for NeedToMe AI Chat.
 */
final class NeedToMeAiChatHooks {

  /**
   * Constructs the hook implementations service.
   *
   * @param \Drupal\Core\Routing\AdminContext $adminContext
   *   The admin route context.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\needtome_ai_chat\DrupalHost $host
   *   The NeedToMe AI Chat Drupal host.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleExtensionList
   *   The module extension list.
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $fileUrlGenerator
   *   The file URL generator.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state storage.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $keyValueFactory
   *   The key-value store factory.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param object|null $cspNonce
   *   The nonce service of the optional CSP module, if it is installed.
   */
  public function __construct(
    private readonly AdminContext $adminContext,
    private readonly RequestStack $requestStack,
    #[Autowire(service: 'needtome_ai_chat.host')]
    private readonly DrupalHost $host,
    private readonly LanguageManagerInterface $languageManager,
    #[Autowire(service: 'extension.list.module')]
    private readonly ModuleExtensionList $moduleExtensionList,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly QueueFactory $queueFactory,
    #[Autowire(service: 'csp.nonce')]
    private readonly ?object $cspNonce = NULL,
  ) {}

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $attachments['#cache']['tags'][] = 'needtome_ai_chat_widget';
    $attachments['#cache']['contexts'][] = 'languages:language_interface';
    if ($this->adminContext->isAdminRoute()) {
      return;
    }
    // Page rules make the result differ between paths of one route.
    if ($this->hasPageRules()) {
      $attachments['#cache']['contexts'][] = 'url.path';
    }
    $request = $this->requestStack->getCurrentRequest();
    if (!$request || $request->getRequestFormat() !== 'html') {
      return;
    }
    $accept = strtolower((string) $request->headers->get('Accept', ''));
    if ($accept !== '' && !str_contains($accept, 'text/html') && !str_contains($accept, '*/*')) {
      return;
    }

    $lang = $this->languageManager->getCurrentLanguage()->getId();
    $options = (new WidgetTag())->options($this->host, $lang, $request->getRequestUri());
    if ($options === NULL) {
      return;
    }
    $extensionPath = $this->moduleExtensionList->getPath('needtome_ai_chat');
    $loader = $this->fileUrlGenerator->generateAbsoluteString($extensionPath . '/assets/aiwc-loader.js');
    $json = json_encode($options, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
      return;
    }

    $attributes = [
      'src' => $loader,
      'defer' => TRUE,
      'data-aiworker-chat-options' => $json,
    ];
    if ($this->moduleHandler->moduleExists('csp') && $this->cspNonce !== NULL && method_exists($this->cspNonce, 'getValue')) {
      $nonce = $this->cspNonce->getValue();
      if (is_string($nonce) && $nonce !== '') {
        $attributes['nonce'] = $nonce;
      }
    }
    $attachments['#attached']['html_head'][] = [
      [
        '#type' => 'html_tag',
        '#tag' => 'script',
        '#attributes' => $attributes,
      ],
      'needtome_ai_chat_widget',
    ];
  }

  /**
   * Tells whether any chat is limited to, or hidden on, certain pages.
   */
  private function hasPageRules(): bool {
    $registry = new ChatRegistry($this->host);
    foreach ($registry->ids() as $id) {
      $chat = $registry->scoped($id);
      $options = $chat ? $chat->settingGet('widget_options', []) : [];
      if (is_array($options) && ($options['pages_mode'] ?? 'all') !== 'all') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Adds the active chat endpoints to the CSP policy.
   */
  public function cspPolicyAlter($policy, $response): void {
    if (!$this->moduleHandler->moduleExists('csp') || !is_object($policy)
      || (!method_exists($policy, 'fallbackAwareAppendIfEnabled') && !method_exists($policy, 'appendDirective'))) {
      return;
    }
    $request = $this->requestStack->getCurrentRequest();
    $adminContext = $this->adminContext->isAdminRoute();
    $adminPreview = $adminContext && $request && $request->attributes->get('_route') === 'needtome_ai_chat.admin';
    if ($adminContext && !$adminPreview) {
      return;
    }
    if (!$request) {
      return;
    }
    $host = $this->host;
    $widgetTag = new WidgetTag();
    if (!$adminPreview) {
      if ($request->getRequestFormat() !== 'html') {
        return;
      }
      $accept = strtolower((string) $request->headers->get('Accept', ''));
      if ($accept !== '' && !str_contains($accept, 'text/html') && !str_contains($accept, '*/*')) {
        return;
      }
      $lang = $this->languageManager->getCurrentLanguage()->getId();
      if ($widgetTag->options($host, $lang, $request->getRequestUri()) === NULL) {
        return;
      }
    }
    $sources = $widgetTag->cspSources($host->base());
    self::appendCspSourcesToPolicy($policy, $sources);
  }

  /**
   * Adds widget sources through the CSP module's fallback-aware API.
   *
   * @param object $policy
   *   The CSP policy object.
   * @param array<string, array<int, string>> $sources
   *   Sources grouped by CSP directive.
   */
  public static function appendCspSourcesToPolicy(object $policy, array $sources): void {
    $fallbackAware = method_exists($policy, 'fallbackAwareAppendIfEnabled');
    if (!$fallbackAware && !method_exists($policy, 'appendDirective')) {
      return;
    }
    $policyClass = get_class($policy);
    foreach ($sources as $directive => $values) {
      if (method_exists($policyClass, 'isValidDirectiveName') && !$policyClass::isValidDirectiveName($directive)) {
        continue;
      }
      if ($fallbackAware) {
        $policy->fallbackAwareAppendIfEnabled($directive, $values);
        continue;
      }
      // Older CSP releases have no fallback-aware API.
      foreach ($values as $value) {
        $policy->appendDirective($directive, $value);
      }
    }
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $config = $this->configFactory->get('needtome_ai_chat.settings');
    $interval = max(3600, (int) $config->get('sync_interval'));
    $state = $this->state;
    $now = $this->time->getRequestTime();
    $store = $this->keyValueFactory->get('needtome_ai_chat');
    // The chat list is module configuration, the sync state stays in key-value.
    $ids = $this->host->settingGet('chat_registry', ['chat1']);
    $manualDue = FALSE;
    foreach (is_array($ids) ? $ids : ['chat1'] as $id) {
      $key = $id === 'chat1' ? 'sync_state' : 'chat:' . $id . ':sync_state';
      $sync = $store->get($key, []);
      $request = is_array($sync) ? ($sync['manual_request'] ?? NULL) : NULL;
      $next = is_array($request) && !empty($request['next_attempt_at']) ? strtotime((string) $request['next_attempt_at']) : FALSE;
      if (is_array($request) && (!$next || $next <= $now)) {
        $manualDue = TRUE;
        break;
      }
    }
    if (!$manualDue && $now - (int) $state->get('needtome_ai_chat.last_enqueued', 0) < $interval) {
      return;
    }
    $this->queueFactory->get('needtome_ai_chat_sync')->createItem(['pages' => TRUE, 'products' => TRUE]);
    $state->set('needtome_ai_chat.last_enqueued', $now);
  }

}

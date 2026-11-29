<?php

namespace Drupal\needtome_ai_chat\EventSubscriber;

use Drupal\needtome_ai_chat\Hook\NeedToMeAiChatHooks;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Connects the optional CSP module event to the widget policy alterer.
 */
final class CspPolicyEventSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return ['csp.policy_alter' => ['onCspPolicyAlter', 0]];
  }

  /**
   * Adds the chat service sources when a widget is active on the response.
   */
  public function onCspPolicyAlter(object $event): void {
    if (!method_exists($event, 'getPolicy') || !method_exists($event, 'getResponse')) {
      return;
    }

    (new NeedToMeAiChatHooks())->cspPolicyAlter($event->getPolicy(), $event->getResponse());
  }

}

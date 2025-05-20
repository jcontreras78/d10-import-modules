<?php
namespace Drupal\txc_users_import\Controller;

use Symfony\Component\HttpFoundation\Response;

class TestController {
  public function test() {
    return new Response('Drush command file test successful.');
  }
}


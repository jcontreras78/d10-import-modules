<?php

namespace Drupal\go_to_webinar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class UploadHandlerController extends ControllerBase {

  public function handle(Request $request): JsonResponse {
    $file = $request->files->get('webinar_file');

    if ($file instanceof UploadedFile && $file->isValid()) {
      // Move file to a temp location or process directly.
      $destination = 'temporary://' . $file->getClientOriginalName();

      // Save the file into the Drupal file system.
      file_put_contents($this->fileSystem()->realpath($destination), file_get_contents($file->getPathname()));

      return new JsonResponse(['status' => 'success']);
    }

    return new JsonResponse(['status' => 'error', 'message' => 'Invalid or missing file'], 400);
  }

  protected function fileSystem() {
    return \Drupal::service('file_system');
  }

}
<?php
/** Takes back the map editor's last change. Answer {notes}. */

use App\Board\EditorRequest;
use App\Board\EditorView;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::handle(static fn (): array => ['notes' => [EditorView::undo()->undo()]]);

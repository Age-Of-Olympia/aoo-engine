<?php

namespace App\View\Action;

use App\Action\Schema\Form\ParameterFieldRenderer;
use App\Action\Schema\Form\RawParamsEditor;
use App\Action\Schema\ParameterSchema;

/**
 * The parameters of one condition or instruction: the typed schema fields, then
 * the raw key→value editor for the keys the schema doesn't model (the whole map
 * when it has no field).
 */
final class ParameterFieldsView
{
    private ParameterFieldRenderer $renderer;
    private RawParamsEditor $rawEditor;

    public function __construct(?ParameterFieldRenderer $renderer = null, ?RawParamsEditor $rawEditor = null)
    {
        $this->renderer = $renderer ?? new ParameterFieldRenderer();
        $this->rawEditor = $rawEditor ?? new RawParamsEditor();
    }

    /**
     * @param array<string, mixed> $params
     * @param string $typedPrefix POST name prefix of the schema fields
     * @param string $rawPrefix   POST name prefix of the raw rows
     */
    public function render(ParameterSchema $schema, array $params, string $typedPrefix, string $rawPrefix): string
    {
        $html = '';
        $reserved = [];
        foreach ($schema->fields() as $field) {
            $reserved[] = $field->key;
            $html .= $this->renderer->render($field, $typedPrefix . '[' . $field->key . ']', $params[$field->key] ?? null);
        }

        return $html . $this->rawEditor->render($rawPrefix, $params, $reserved, $schema->isEmpty());
    }

    /** The options the trait fields suggest; once per form. */
    public function traitDatalist(): string
    {
        return $this->renderer->traitDatalist();
    }
}

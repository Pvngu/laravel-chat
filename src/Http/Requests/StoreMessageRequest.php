<?php

namespace Pvngu\Chat\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Pvngu\Chat\Http\Requests\Concerns\MessageContentRules;
use Pvngu\Chat\Support\ChatConfig;

class StoreMessageRequest extends FormRequest
{
    use MessageContentRules;

    public function rules(): array
    {
        $rules = $this->messageContentRules();
        $rules['body'][] = 'required_without_all:attachments,gif,forwardedFromId';

        return [
            ...$rules,
            'replyToId' => [...$this->unlessOff('replies'), 'nullable', 'string', 'regex:/^'.ChatConfig::ID.'$/D'],
            'forwardedFromId' => [...$this->unlessOff('forwarding'), 'nullable', 'string', 'regex:/^'.ChatConfig::ID.'$/D'],
            // A reply in a thread that shows in the chat too
            'alsoSendToChat' => ['sometimes', 'boolean'],
        ];
    }
}

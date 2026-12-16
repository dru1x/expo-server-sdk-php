<?php

namespace Dru1x\ExpoPush\PushMessage;

use Dru1x\ExpoPush\PushToken\PushToken;
use Dru1x\ExpoPush\PushToken\PushTokenList;
use Dru1x\ExpoPush\Support\ConvertsFromJson;
use Dru1x\ExpoPush\Support\ConvertsToJson;
use InvalidArgumentException;
use JsonSerializable;

final readonly class PushMessage implements JsonSerializable
{
    use ConvertsFromJson;
    use ConvertsToJson;

    /**
     * @param array<mixed>|object|null $data
     */
    public function __construct(
        public PushTokenList|PushToken $to,
        public ?string                 $title = null,
        public ?string                 $subtitle = null,
        public ?string                 $body = null,
        public ?int                    $ttl = null,
        public array|object|null       $data = null,
        public ?int                    $expiration = null,
        public ?Priority               $priority = null,
        public ?string                 $sound = null,
        public ?int                    $badge = null,
        public ?InterruptionLevel      $interruptionLevel = null,
        public ?string                 $channelId = null,
        public ?string                 $icon = null,
        public ?RichContent            $richContent = null,
        public ?string                 $categoryId = null,
        public ?string                 $collapseId = null,
        public ?string                 $tag = null,
        public ?bool                   $mutableContent = null,
        public ?bool                   $contentAvailable = null,
    ) {}

    // Helpers ----

    /**
     * Make a copy of this PushMessage, optionally overriding the recipients
     *
     * @param PushTokenList|PushToken|null $to
     *
     * @return self
     */
    public function copy(PushTokenList|PushToken|null $to = null): self
    {
        return new PushMessage(
            to: $to ?? clone $this->to,
            title: $this->title,
            subtitle: $this->subtitle,
            body: $this->body,
            ttl: $this->ttl,
            data: $this->data,
            expiration: $this->expiration,
            priority: $this->priority,
            sound: $this->sound,
            badge: $this->badge,
            interruptionLevel: $this->interruptionLevel,
            channelId: $this->channelId,
            icon: $this->icon,
            richContent: $this->richContent ? clone $this->richContent : null,
            categoryId: $this->categoryId,
            collapseId: $this->collapseId,
            tag: $this->tag,
            mutableContent: $this->mutableContent,
            contentAvailable: $this->contentAvailable,
        );
    }

    /**
     * Get the number of tokens to which this PushMessage will be sent.
     *
     * @return int
     */
    public function tokenCount(): int
    {
        return $this->allTokens()->count();
    }

    /**
     * Get all the push tokens to which this PushMessage will be sent.
     *
     * This will always return a PushTokenList, even if only a single PushToken has been supplied.
     */
    public function allTokens(): PushTokenList
    {
        return $this->to instanceof PushTokenList
            ? PushTokenList::make($this->to)
            : new PushTokenList([$this->to]);
    }

    // Internals ----

    /**
     * @inheritDoc
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $allFields = get_object_vars($this);

        $allFields['data'] = isset($allFields['data']) ? (object) $allFields['data'] : null;

        return array_filter($allFields, fn(mixed $value) => !is_null($value));
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (!isset($data['to']) || !is_array($data['to']) && !is_string($data['to'])) {
            throw new InvalidArgumentException('A push message requires at least one recipient token');
        }

        $data['to'] = is_array($data['to'])
            ? PushTokenList::fromArray($data['to'])
            : PushToken::fromString($data['to']);

        // Accept Expo's deprecated `_contentAvailable` key as an alias for `contentAvailable`
        if (array_key_exists('_contentAvailable', $data)) {
            $data['contentAvailable'] ??= $data['_contentAvailable'];
            unset($data['_contentAvailable']);
        }

        if (isset($data['priority'])) {
            $data['priority'] = Priority::from($data['priority']);
        }

        if (isset($data['interruptionLevel'])) {
            $data['interruptionLevel'] = InterruptionLevel::from($data['interruptionLevel']);
        }

        if (isset($data['richContent'])) {
            $data['richContent'] = RichContent::fromArray($data['richContent']);
        }

        return new self(...$data);
    }
}

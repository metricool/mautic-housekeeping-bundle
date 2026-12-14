<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\DTO;

/**
 * The fields that decide whether a segment email can send: published, and the end of its sending.
 */
final class EmailPublishState
{
    /**
     * Holds an email's publish fields.
     *
     * @param bool                    $isPublished whether the email is published
     * @param \DateTimeInterface|null $publishDown when its sending ends, or null for no end
     */
    public function __construct(
        public readonly bool $isPublished,
        public readonly ?\DateTimeInterface $publishDown,
    ) {
    }

    /**
     * Tells whether the email cannot send at a time: it is unpublished, or its sending ended.
     *
     * @param \DateTimeInterface $now the time to check
     *
     * @return bool true when the email is closed at that time
     */
    public function isClosedAt(\DateTimeInterface $now): bool
    {
        return !$this->isPublished || (null !== $this->publishDown && $this->publishDown <= $now);
    }

    /**
     * Tells whether this state lets the email send for longer than an earlier state that had an end: the end is later, or removed.
     *
     * @param self $earlier the state before the change
     *
     * @return bool true when the sending now ends later than before, or never
     */
    public function hasLaterEndThan(self $earlier): bool
    {
        if (null === $earlier->publishDown) {
            return false;
        }

        return null === $this->publishDown || $this->publishDown > $earlier->publishDown;
    }
}

<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Shipping;

/**
 * A business decline returned from a shipping callback, as data rather than as an exception.
 *
 * Modelling the decline as a value is what allows the callback to answer HTTP 200 while still
 * saying "no": the wallet needs a payload it can render, and an exception would produce a 5xx that
 * breaks the wallet sheet instead of declining inside it.
 *
 * @see ErrorCode For the codes and when each applies.
 */
final readonly class ShippingError implements \JsonSerializable
{
    public string $message;

    /**
     * @param ErrorCode $code The wallet-neutral decline code.
     * @param string $message The explanation for the customer, shown in the wallet where the
     *        wallet supports it (e.g. 'We do not ship to the selected country'). Write it in the
     *        language of the callback request, and keep order identifiers and internal rule names
     *        out of it.
     * @throws \InvalidArgumentException If the message is blank.
     */
    public function __construct(
        public ErrorCode $code,
        string $message,
    ) {
        $message = trim($message);

        if ($message === '') {
            throw new \InvalidArgumentException('A shipping decline needs a message for the customer.');
        }

        $this->message = $message;
    }

    /**
     * @return array{error: string, message: string} The decline as it is serialized into the
     *         callback response.
     */
    public function jsonSerialize(): array
    {
        return [
            'error' => $this->code->value,
            'message' => $this->message,
        ];
    }
}

export function editExtraBalance(received, payable, refunded = 0, pending = 0) {
    const extraReceived = Math.max(0, received - refunded - payable);
    return { extraReceived, extraAvailable: Math.max(0, extraReceived - pending) };
}

// The sums of the pay page with a code and with tokens (plan-WP-14, price step). Every sum comes from the server: a code that is typed, or
// tokens that are switched on, ask for it and nothing is held by it. When the page itself comes anew, its sums know nothing of the wish
// that stands here, so they are asked for once more.
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import type { PriceAnswer, PriceDiscount, Quote } from '@/types/payment-pages';

const ANSWER_MS = 15_000;

/** What the person wants beside the wallet. */
export type PriceWish = { code: string | null; usesTokens: boolean };

const wishOf = (discount: PriceDiscount | null): PriceWish => ({
    code: discount?.code ?? null,
    usesTokens: discount?.usesTokens ?? false,
});

export type Price = PriceAnswer & {
    wish: PriceWish;
    /** One more with every sum that the person asked for: another sum then is no surprise. */
    turn: number;
    /** The sums are on their way: nothing can be paid until they are here. */
    asking: boolean;
    /** What the server said about the code. */
    codeError: string | null;
    /** No answer came. The sums on the page are those of before. */
    lost: boolean;
    ask: (wish: PriceWish) => void;
    /** Another code is typed: what was said about the one before is over. */
    forgetCodeError: () => void;
};

export function usePrice(page: PriceAnswer): Price {
    const [answer, setAnswer] = useState(page);
    const [wish, setWish] = useState(() => wishOf(page.discount));
    const [turn, setTurn] = useState(0);
    const [asking, setAsking] = useState(false);
    const [codeError, setCodeError] = useState<string | null>(null);
    const [lost, setLost] = useState(false);
    const [given, setGiven] = useState<Quote>(page.withoutWallet);
    /** The question that is out. What an older one still says is not heard. */
    const out = useRef<AbortController | null>(null);
    const url = page.discount?.url ?? null;

    const send = async (wanted: PriceWish, byPerson: boolean) => {
        if (url === null) {
            return;
        }

        const mine = new AbortController();
        out.current?.abort();
        out.current = mine;
        setAsking(true);
        setLost(false);
        setCodeError(null);
        const limit = window.setTimeout(() => mine.abort(), ANSWER_MS);
        const result = await requestJson<PriceAnswer>(url, {
            body: { coupon: wanted.code, use_tokens: wanted.usesTokens },
            signal: mine.signal,
        });
        window.clearTimeout(limit);

        if (out.current !== mine) {
            return;
        }

        out.current = null;
        setAsking(false);

        if (result.ok) {
            setAnswer(result.data);
            setWish({ ...wanted, code: result.data.discount?.code ?? null });
            setTurn((now) => now + (byPerson ? 1 : 0));
        } else if (
            result.errors.coupon !== undefined ||
            result.status === 429
        ) {
            setCodeError(result.errors.coupon ?? result.message);

            if (!byPerson && wanted.code !== null) {
                // The code was fine before and is not any more: the sum without it, and the words why.
                const why = result.errors.coupon ?? result.message;
                await send({ ...wanted, code: null }, false);
                setCodeError(why);
            }
        } else {
            setLost(true);
        }
    };
    const again = useEffectEvent(() => void send(wish, false));

    // The page came anew.
    if (given !== page.withoutWallet) {
        const own = wishOf(page.discount);

        setGiven(page.withoutWallet);

        if (own.code === wish.code && own.usesTokens === wish.usesTokens) {
            setAnswer(page);
        } else {
            setAsking(true);
        }
    }

    const isBehind = asking && given === page.withoutWallet;

    useEffect(() => {
        // Set above, while the page was drawn: the question itself goes out here.
        if (isBehind && out.current === null) {
            again();
        }
    }, [isBehind, given]);

    useEffect(
        () => () => {
            out.current?.abort();
            out.current = null;
        },
        [],
    );

    return {
        ...answer,
        wish,
        turn,
        asking,
        codeError,
        lost,
        ask: (wanted) => void send(wanted, true),
        forgetCodeError: () => setCodeError(null),
    };
}

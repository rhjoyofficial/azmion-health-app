// The live line of a talk with the helper: it says only "ask again". A file of its own, loaded after the page stands (kit/call/live.tsx).
import { useEcho } from '@/lib/echo';

const MOVED = ['.ai_chat.moved'];

export default function LiveTalk({
    talkId,
    onNews,
}: {
    talkId: string;
    onNews: () => void;
}) {
    useEcho(`ai-chat-sessions.${talkId}`, MOVED, onNews, [onNews]);

    return null;
}

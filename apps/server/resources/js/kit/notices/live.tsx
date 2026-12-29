// The live line of the notice centre. A file of its own, loaded only by that page and only after it stands: Echo and Pusher weigh as
// much as a page. The event says that there is news and nothing of what it says, so the page asks the server.
import { useEcho } from '@/lib/echo';

export default function LiveNotices({
    userId,
    onNews,
}: {
    userId: string;
    onNews: () => void;
}) {
    useEcho(`users.${userId}`, '.notification.created', onNews, [onNews]);

    return null;
}

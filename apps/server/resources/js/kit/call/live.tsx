// The live line of a call. A file of its own, loaded after the page stands: Echo and Pusher weigh as much as a page. An event says only
// "ask again", and the page asks every 10 seconds anyway, so a call works without this line.
import { useEcho } from '@/lib/echo';

/** What the events of the channel are about. */
export type CallNews = 'state' | 'messages' | 'papers';

const EVENTS = {
    state: [
        '.consult.state_changed',
        '.consult.ring',
        '.consult.ring_declined',
    ],
    messages: ['.consult.message_created'],
    papers: ['.consult.file_shared'],
};

export default function LiveCall({
    channel,
    onNews,
}: {
    channel: string;
    onNews: (what: CallNews) => void;
}) {
    useEcho(channel, EVENTS.state, () => onNews('state'), [onNews]);
    useEcho(channel, EVENTS.messages, () => onNews('messages'), [onNews]);
    useEcho(channel, EVENTS.papers, () => onNews('papers'), [onNews]);

    return null;
}

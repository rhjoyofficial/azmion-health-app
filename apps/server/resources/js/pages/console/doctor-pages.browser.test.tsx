// The other pages of the working place of a doctor (plan-WP-19) in a real browser. Here and not beside the workspace: they have the
// words of the console, and the workspace has a list of its own.
import { everyLookOf } from '@/kit/test/every-look';
import { shelf } from '@/kit/test/work-samples';
import Chats from './chats/index';
import { chat, heldByOther, inbox, numbers } from './chats/samples';
import Chat from './chats/show';
import Unfinished from './office/unfinished';
import Performance from './performance/index';
import Templates from './templates/index';

everyLookOf([
    [
        'the chats',
        <Chats
            key="chats"
            inbox={{ ...inbox, ofShift: [heldByOther] }}
            reasonMinChars={10}
        />,
    ],
    ['one chat', <Chat key="chat" chat={chat} />],
    [
        'the templates',
        <Templates
            key="templates"
            shelf={shelf}
            url="/console/templates"
            favouritesUrl="/console/favourites"
        />,
    ],
    ['the numbers', <Performance key="numbers" numbers={numbers} />],
    [
        'left open',
        <Unfinished
            key="unfinished"
            rows={[
                {
                    doctorName: 'Kamal Uddin',
                    endedAt: '2027-01-15T04:00:00Z',
                    closeUrl: '/console/office/consults/c1/close-for-doctor',
                },
            ]}
            reasonMinChars={10}
            ownStepUp={null}
        />,
    ],
]);

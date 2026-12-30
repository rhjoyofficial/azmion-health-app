// "The doctor cannot come" (plan-WP-19, DC-21) for the doctor, in the real browser: every state, every look.
import { everyLook } from '@/kit/test/every-look';
import ConsoleCannotCome from './cannot-come';
import ConsoleBookings from './index';
import {
    cannotCome,
    closedFor,
    doctorDay,
    nobodyFree,
    passed,
    visit,
    waiting,
} from './samples';

const CONSOLE = '/console/bookings/b-1/pass-doctors';

everyLook({
    'DC-21-pass': { url: CONSOLE, node: <ConsoleCannotCome {...cannotCome} /> },
    'DC-21-waits': { url: CONSOLE, node: <ConsoleCannotCome {...waiting} /> },
    'DC-21-nobody': {
        url: CONSOLE,
        node: <ConsoleCannotCome {...nobodyFree} />,
    },
    'DC-21-closed': {
        url: CONSOLE,
        node: <ConsoleCannotCome {...closedFor('by_the_hour')} />,
    },
    'DC-21-list': {
        url: '/console/bookings',
        node: <ConsoleBookings {...doctorDay([visit, passed])} />,
    },
});

// The page of our services (AD-59) in every look: light and dark, both languages, a phone of 360 also with large letters.
import { everyLook } from '@/kit/test/every-look';
import System from './index';
import { systemPage } from './samples';

everyLook({
    system: { url: '/admin/system', node: <System {...systemPage()} /> },
});

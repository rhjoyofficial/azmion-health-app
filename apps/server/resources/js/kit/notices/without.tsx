// What stands here may fail: then it is not there, and the page goes on without it.
import { Component } from 'react';
import type { ReactNode } from 'react';

export class WithoutIt extends Component<
    { children: ReactNode },
    { failed: boolean }
> {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    render() {
        return this.state.failed ? null : this.props.children;
    }
}

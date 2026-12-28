import { Button } from '@/Components/ui/button';
import GuestLayout from '@/Layouts/GuestLayout';
import { Head, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

interface Props {
    retryAfter: number;
    retryUrl: string;
}

export default function SsoUnavailable({ retryAfter, retryUrl }: Props) {
    const delay = Number.isFinite(retryAfter)
        ? Math.min(300, Math.max(1, Math.ceil(retryAfter)))
        : 1;
    const [remaining, setRemaining] = useState(delay);
    const [retrying, setRetrying] = useState(false);

    useEffect(() => {
        const deadline = Date.now() + delay * 1000;
        setRemaining(delay);
        setRetrying(false);
        const timer = window.setInterval(() => {
            const seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
            setRemaining(seconds);
            if (seconds === 0) window.clearInterval(timer);
        }, 250);
        return () => window.clearInterval(timer);
    }, [delay, retryUrl]);

    return (
        <GuestLayout>
            <Head title="Access check temporarily unavailable" />
            <main className="space-y-4" aria-labelledby="sso-unavailable-title">
                <h1 id="sso-unavailable-title" className="text-xl font-semibold">
                    Access check temporarily unavailable
                </h1>
                <p className="text-sm text-muted-foreground">
                    LGU SSO could not confirm your current OPTS access. Wait before trying again.
                </p>
                <p id="sso-retry-status" role="status" className="text-sm text-muted-foreground">
                    {remaining > 0
                        ? `You can retry in ${remaining} ${remaining === 1 ? 'second' : 'seconds'}.`
                        : 'You can try checking your access again.'}
                </p>
                <Button
                    type="button"
                    disabled={remaining > 0 || retrying}
                    aria-describedby="sso-retry-status"
                    onClick={() => {
                        if (remaining > 0 || retrying) return;
                        setRetrying(true);
                        router.get(retryUrl, {}, { preserveState: false, onFinish: () => setRetrying(false) });
                    }}
                >
                    {retrying ? 'Checking access…' : 'Retry access check'}
                </Button>
                <p className="text-sm text-muted-foreground">
                    If you were saving a record, check its details before submitting it again.
                </p>
            </main>
        </GuestLayout>
    );
}

import { usePage } from '@inertiajs/react';
import { MenuIcon, PanelLeftCloseIcon } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';

import { AppSidebar } from '@/components/app-sidebar';
import { FlashToast } from '@/components/flash-toast';
import { Button } from '@/components/ui/button';
import { Sheet, SheetClose, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet';
import { Toaster } from '@/components/ui/toast';
import { TooltipProvider } from '@/components/ui/tooltip';

export default function AppLayout({ children }: { children: ReactNode }) {
    const { url } = usePage();
    const [drawerOpen, setDrawerOpen] = useState(false);

    useEffect(() => setDrawerOpen(false), [url]);

    return (
        <>
            <Toaster>
                <TooltipProvider>
                    <div className="min-h-screen lg:grid lg:grid-cols-[minmax(14rem,1fr)_minmax(0,72rem)_minmax(0,1fr)]">
                        <div className="hidden border-r bg-sidebar lg:block">
                            <aside className="sticky top-0 ml-auto h-screen w-full max-w-56 overflow-y-auto">
                                <AppSidebar />
                            </aside>
                        </div>

                        <div className="min-w-0">
                            <header className="sticky top-0 z-20 flex items-center justify-between border-b bg-card/90 px-4 py-3 backdrop-blur lg:hidden">
                                <Sheet open={drawerOpen} onOpenChange={setDrawerOpen}>
                                    <SheetTrigger
                                        render={<Button variant="ghost" size="icon" aria-label="Open navigation" />}
                                    >
                                        <MenuIcon />
                                    </SheetTrigger>
                                    <SheetContent
                                        side="left"
                                        showCloseButton={false}
                                        className="w-72 max-w-[85%] bg-sidebar"
                                    >
                                        <SheetHeader className="flex-row justify-end pb-0">
                                            <SheetTitle className="sr-only">Navigation</SheetTitle>
                                            <SheetClose
                                                render={
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label="Collapse navigation"
                                                    />
                                                }
                                            >
                                                <PanelLeftCloseIcon />
                                            </SheetClose>
                                        </SheetHeader>
                                        <div className="overflow-y-auto">
                                            <AppSidebar />
                                        </div>
                                    </SheetContent>
                                </Sheet>
                            </header>

                            <main className="px-4 py-8 sm:px-8 sm:py-10">{children}</main>
                        </div>

                        <div className="hidden lg:block" aria-hidden />
                    </div>
                </TooltipProvider>
            </Toaster>
            <FlashToast />
        </>
    );
}

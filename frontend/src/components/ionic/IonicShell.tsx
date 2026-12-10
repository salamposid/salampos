import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
  IonApp,
  IonButton,
  IonButtons,
  IonContent,
  IonFooter,
  IonHeader,
  IonIcon,
  IonItem,
  IonLabel,
  IonList,
  IonListHeader,
  IonMenu,
  IonMenuButton,
  IonMenuToggle,
  IonModal,
  IonPage,
  IonSplitPane,
  IonTabBar,
  IonTabButton,
  IonTitle,
  IonToolbar,
  setupIonicReact,
} from '@ionic/react';
import {
  appsOutline,
  cartOutline,
  logInOutline,
  logOutOutline,
  personCircleOutline,
  shieldCheckmarkOutline,
  timeOutline,
} from 'ionicons/icons';
import './ionic-isolated.css';

import type { BusinessTab } from '../../App';
import { useDeviceMode } from '../../hooks/useDeviceMode';
import { useExperience } from '../../hooks/useExperience';
import { usePosStore } from '../../stores/usePosStore';
import { usePlatformStore } from '../../stores/usePlatformStore';
import { normalizeUserRole } from '../../utils/navigation';
import {
  buildMobileNavigationSlots,
  getUnifiedNavigationItems,
  groupUnifiedNavigation,
} from '../navigation/navigationConfig';

setupIonicReact({
  mode: 'md',
});

interface IonicShellProps {
  activeTab: BusinessTab;
  activeTabTitle: string;
  setActiveTab: (tab: BusinessTab) => void;
  tenantName: string;
  currentUser?: any;
  onLogout?: () => void;
  onOpenLoginModal?: () => void;
  children: React.ReactNode;
}

/**
 * Presentation Shell khusus Mobile (< 768px) dan Tablet (768px–1023px)
 * berbasis Ionic React. Menggunakan 100% routing, role, dan business logic
 * yang sama dengan Web Desktop tanpa memengaruhi tampilan Desktop >= 1024px.
 */
export const IonicShell: React.FC<IonicShellProps> = ({
  activeTab,
  activeTabTitle,
  setActiveTab,
  tenantName,
  currentUser,
  onLogout,
  onOpenLoginModal,
  children,
}) => {
  const { isMobile, isTablet } = useDeviceMode();
  const { config: experienceConfig } = useExperience();
  const { activeShift, setIsShiftModalOpen } = usePosStore();
  const { setAppContext } = usePlatformStore();

  const [isMoreModalOpen, setIsMoreModalOpen] = useState(false);
  const [isAccountModalOpen, setIsAccountModalOpen] = useState(false);
  const menuRef = useRef<HTMLIonMenuElement | null>(null);

  useEffect(() => {
    if (activeTab === 'pos') {
      menuRef.current?.close().catch(() => {});
    }
  }, [activeTab]);

  const userRole = normalizeUserRole(currentUser?.role, currentUser?.email);

  const { visibleGroups, primarySlots, drawerItems } = useMemo(() => {
    const items = getUnifiedNavigationItems(experienceConfig, userRole);
    const groups = groupUnifiedNavigation(items);
    const mobileNav = buildMobileNavigationSlots(items, experienceConfig, userRole, 4);
    return {
      visibleGroups: groups,
      primarySlots: mobileNav.primarySlots,
      drawerItems: mobileNav.drawerItems,
    };
  }, [experienceConfig, userRole]);

  const primaryTabIds: BusinessTab[] = [...primarySlots.map((s) => s.id), 'pos'];
  const isMoreActive = !primaryTabIds.includes(activeTab);

  const shiftLabel =
    activeShift && activeShift.status === 'open'
      ? `#${activeShift.shift_number}`
      : 'Shift';

  const handleTabSelect = (tab: BusinessTab) => {
    setIsMoreModalOpen(false);
    setActiveTab(tab);
  };

  return (
    <div className="salampos-ionic-root">
      <IonApp>
        <IonSplitPane
          contentId="salampos-ionic-main"
          className="salampos-split-pane"
          when={isTablet && activeTab !== 'pos' ? 'md' : false}
        >
          {/* Tablet & Slide-Over Navigation Menu */}
          <IonMenu ref={menuRef} contentId="salampos-ionic-main" menuId="salampos-ionic-menu" type="overlay">
            <IonHeader>
              <IonToolbar className="salampos-toolbar">
                <IonTitle className="text-sm font-extrabold">{tenantName}</IonTitle>
              </IonToolbar>
            </IonHeader>
            <IonContent>
              <IonList lines="none" className="py-2">
                {visibleGroups.map((group) => (
                  <React.Fragment key={group.title}>
                    <IonListHeader className="text-[11px] font-extrabold uppercase tracking-wider text-slate-400">
                      {group.title}
                    </IonListHeader>
                    {group.items.map((item) => {
                      const Icon = item.IconComponent;
                      const isActive = activeTab === item.id;
                      return (
                        <IonMenuToggle key={item.id} autoHide={false}>
                          <IonItem
                            button
                            detail={false}
                            color={isActive ? 'primary' : undefined}
                            onClick={() => handleTabSelect(item.id)}
                            className="mx-2 my-0.5 rounded-xl"
                          >
                            <span slot="start" className="mr-2.5 flex items-center">
                              <Icon
                                className={`w-4 h-4 ${
                                  isActive ? 'text-white' : 'text-teal-700'
                                }`}
                              />
                            </span>
                            <IonLabel className="text-xs font-bold">{item.label}</IonLabel>
                          </IonItem>
                        </IonMenuToggle>
                      );
                    })}
                  </React.Fragment>
                ))}
              </IonList>
            </IonContent>
            <IonFooter>
              <IonToolbar>
                <div className="px-3 py-2 flex items-center justify-between gap-2">
                  {currentUser ? (
                    <IonButton
                      fill="outline"
                      color="danger"
                      size="small"
                      expand="block"
                      className="w-full"
                      onClick={() => onLogout?.()}
                    >
                      <IonIcon slot="start" icon={logOutOutline} />
                      Keluar
                    </IonButton>
                  ) : (
                    <IonButton
                      color="primary"
                      size="small"
                      expand="block"
                      className="w-full"
                      onClick={() => onOpenLoginModal?.()}
                    >
                      <IonIcon slot="start" icon={logInOutline} />
                      Masuk Akun
                    </IonButton>
                  )}
                </div>
              </IonToolbar>
            </IonFooter>
          </IonMenu>

          {/* Main Active View Page */}
          <IonPage id="salampos-ionic-main">
            <IonHeader>
              <IonToolbar className="salampos-toolbar">
                <IonButtons slot="start">
                  <IonMenuButton menu="salampos-ionic-menu" autoHide={false} />
                </IonButtons>
                <IonTitle className="text-[15px] font-extrabold">
                  {activeTab === 'pos' ? tenantName : activeTabTitle}
                </IonTitle>
                <IonButtons slot="end">
                  {activeTab !== 'pos' && (
                    <IonButton
                      onClick={() => handleTabSelect('pos')}
                      aria-label="Buka Kasir"
                      className="text-xs font-bold"
                    >
                      <IonIcon slot="start" icon={cartOutline} />
                      {!isMobile && 'Kasir'}
                    </IonButton>
                  )}
                  <IonButton
                    onClick={() => setIsShiftModalOpen(true)}
                    aria-label="Informasi Shift"
                    className="text-xs font-bold"
                  >
                    <IonIcon slot="start" icon={timeOutline} />
                    {!isMobile && shiftLabel}
                  </IonButton>
                  <IonButton
                    onClick={() =>
                      currentUser ? setIsAccountModalOpen(true) : onOpenLoginModal?.()
                    }
                    aria-label={currentUser ? 'Menu Akun' : 'Masuk Akun'}
                  >
                    <IonIcon
                      slot="icon-only"
                      icon={currentUser ? personCircleOutline : logInOutline}
                    />
                  </IonButton>
                </IonButtons>
              </IonToolbar>
            </IonHeader>

            {/* Konten Modul SalamPOS (mempertahankan layout internal & scroll masing-masing screen) */}
            <div className="salampos-ionic-main-slot">{children}</div>

            {/* Mobile Native Bottom TabBar: Beranda, Produk, Transaksi, Laporan, Lainnya */}
            {isMobile && activeTab !== 'pos' && (
              <IonTabBar className="salampos-tabbar">
                {primarySlots.map((slotItem) => (
                  <IonTabButton
                    key={slotItem.id}
                    tab={slotItem.id}
                    selected={activeTab === slotItem.id}
                    onClick={() => handleTabSelect(slotItem.id)}
                  >
                    <slotItem.IconComponent className="w-5 h-5 mb-0.5" />
                    <IonLabel>{slotItem.short_label}</IonLabel>
                  </IonTabButton>
                ))}

                <IonTabButton
                  tab="more"
                  selected={isMoreActive}
                  onClick={() => setIsMoreModalOpen(true)}
                >
                  <IonIcon icon={appsOutline} />
                  <IonLabel>Lainnya</IonLabel>
                </IonTabButton>
              </IonTabBar>
            )}
          </IonPage>
        </IonSplitPane>

        {/* Native Ionic Sheet Modal untuk Menu "Lainnya" di Mobile */}
        <IonModal
          isOpen={isMoreModalOpen}
          onDidDismiss={() => setIsMoreModalOpen(false)}
          initialBreakpoint={0.65}
          breakpoints={[0, 0.65, 0.9]}
        >
          <IonHeader>
            <IonToolbar>
              <IonTitle className="text-sm font-extrabold">Modul & Pengaturan</IonTitle>
              <IonButtons slot="end">
                <IonButton onClick={() => setIsMoreModalOpen(false)}>Tutup</IonButton>
              </IonButtons>
            </IonToolbar>
          </IonHeader>
          <IonContent className="ion-padding">
            <div className="grid grid-cols-2 gap-3 p-4">
              {drawerItems.map((item) => {
                const Icon = item.IconComponent;
                const isItemActive = activeTab === item.id;
                return (
                  <button
                    key={item.id}
                    type="button"
                    onClick={() => handleTabSelect(item.id)}
                    className={`min-h-[68px] p-3 rounded-2xl border flex flex-col items-center justify-center gap-1.5 transition-all active:scale-95 ${
                      isItemActive
                        ? 'bg-teal-50 border-teal-300 text-[#0F766E] font-bold'
                        : 'bg-slate-50 border-slate-200 text-slate-700 font-semibold'
                    }`}
                  >
                    <Icon className={`w-6 h-6 ${isItemActive ? 'text-[#0D9488]' : 'text-slate-600'}`} />
                    <span className="text-xs text-center">{item.label}</span>
                  </button>
                );
              })}
            </div>
          </IonContent>
        </IonModal>

        {/* Native Ionic Action Sheet / Modal Akun */}
        <IonModal
          isOpen={isAccountModalOpen}
          onDidDismiss={() => setIsAccountModalOpen(false)}
          initialBreakpoint={0.4}
          breakpoints={[0, 0.4, 0.65]}
        >
          <IonHeader>
            <IonToolbar>
              <IonTitle className="text-sm font-extrabold">Akun Pengguna</IonTitle>
              <IonButtons slot="end">
                <IonButton onClick={() => setIsAccountModalOpen(false)}>Tutup</IonButton>
              </IonButtons>
            </IonToolbar>
          </IonHeader>
          <IonContent>
            <IonList lines="inset" className="py-2">
              <IonItem>
                <IonLabel>
                  <h2 className="font-bold text-sm">{currentUser?.name || 'Pengguna SalamPOS'}</h2>
                  <p className="text-xs text-slate-500">{currentUser?.email || tenantName}</p>
                </IonLabel>
              </IonItem>
              {userRole === 'super_admin' && (
                <IonItem
                  button
                  onClick={() => {
                    setIsAccountModalOpen(false);
                    setAppContext('platform');
                  }}
                >
                  <IonIcon slot="start" icon={shieldCheckmarkOutline} color="primary" />
                  <IonLabel>Buka Platform Console</IonLabel>
                </IonItem>
              )}
              {onLogout && (
                <IonItem
                  button
                  onClick={() => {
                    setIsAccountModalOpen(false);
                    onLogout();
                  }}
                >
                  <IonIcon slot="start" icon={logOutOutline} color="danger" />
                  <IonLabel color="danger">Keluar Akun (Logout)</IonLabel>
                </IonItem>
              )}
            </IonList>
          </IonContent>
        </IonModal>
      </IonApp>
    </div>
  );
};

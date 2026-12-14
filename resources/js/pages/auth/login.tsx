import AppLogoIcon from '@/components/app-logo-icon';
import LocaleDropdown from '@/components/locale-dropdown';
import { APP_VERSION_TEXT } from '@/lib/app-version';
import { Head, Link, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/hide.js';
import '@ui5/webcomponents-icons/dist/show.js';
import {
    type InputDomRef,
    Button,
    CheckBox,
    FlexBox,
    Icon,
    Input,
    Label,
    MessageStrip,
    Text,
    Title,
    Link as Ui5Link,
} from '@ui5/webcomponents-react';
import { FormEventHandler, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import styles from './login.module.css';

interface LoginForm {
    email: string;
    password: string;
    remember: boolean;
    [key: string]: string | boolean;
}

interface LoginProps {
    status?: string;
    canResetPassword: boolean;
}

export default function Login({ status, canResetPassword }: LoginProps) {
    const { t } = useTranslation('auth');
    const [showPassword, setShowPassword] = useState(false);
    const [shake, setShake] = useState(false);
    // React only honours `autoFocus` on native form elements, not on the
    // ui5-input custom element — focus the email field ourselves on mount.
    const emailRef = useRef<InputDomRef>(null);
    useEffect(() => {
        emailRef.current?.focus();
    }, []);
    const { data, setData, post, processing, errors, reset } = useForm<LoginForm>({
        email: '',
        password: '',
        remember: false,
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('login'), {
            onError: () => setShake(true),
            onFinish: () => reset('password'),
        });
    };

    const togglePasswordLabel = showPassword ? t('hidePassword') : t('showPassword');

    return (
        <>
            <Head title="Log in" />
            <div className={styles.page}>
                <div className={styles.formColumn}>
                    <FlexBox alignItems="Center" justifyContent="SpaceBetween">
                        <Link href={route('home')} className={styles.brandLink}>
                            <span style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', width: 32, height: 32 }}>
                                <AppLogoIcon style={{ width: 36, height: 36, fill: 'currentColor' }} />
                            </span>
                            <span className={styles.brandName}>
                                PIM <span className={styles.brandAccent}>Pumpkin</span>
                            </span>
                        </Link>
                        <LocaleDropdown />
                    </FlexBox>

                    <FlexBox alignItems="Center" style={{ flex: 1 }}>
                        <div
                            className={shake ? styles.shake : undefined}
                            onAnimationEnd={(e) => {
                                if (e.target === e.currentTarget) setShake(false);
                            }}
                            style={{ width: '100%', maxWidth: 360, margin: '0 auto' }}
                        >
                            <FlexBox direction="Column" className={styles.stagger} style={{ gap: '1.5rem' }}>
                                <FlexBox direction="Column" style={{ gap: '0.5rem' }}>
                                    <Title level="H1" size="H2" wrappingType="Normal">
                                        {t('signIn')}
                                    </Title>
                                    <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{t('signInSubtitle')}</Text>
                                </FlexBox>

                                {status && (
                                    <MessageStrip design="Positive" hideCloseButton>
                                        {status}
                                    </MessageStrip>
                                )}

                                <form onSubmit={submit}>
                                    <FlexBox direction="Column" className={`${styles.stagger} ${styles.formStagger}`} style={{ gap: '1.5rem' }}>
                                        <FlexBox direction="Column" style={{ gap: '0.25rem' }}>
                                            <Label for="email" required showColon={false}>
                                                {t('emailAddress')}
                                            </Label>
                                            <Input
                                                id="email"
                                                name="email"
                                                type="Email"
                                                required
                                                ref={emailRef}
                                                tabIndex={1}
                                                value={data.email}
                                                onInput={(e) => setData('email', e.target.value)}
                                                placeholder="email@example.com"
                                                valueState={errors.email ? 'Negative' : 'None'}
                                                valueStateMessage={errors.email ? <div>{errors.email}</div> : undefined}
                                                style={{ width: '100%' }}
                                            />
                                        </FlexBox>

                                        <FlexBox direction="Column" style={{ gap: '0.25rem' }}>
                                            <Label for="password" required showColon={false}>
                                                {t('password')}
                                            </Label>
                                            <Input
                                                id="password"
                                                name="password"
                                                type={showPassword ? 'Text' : 'Password'}
                                                required
                                                tabIndex={2}
                                                value={data.password}
                                                onInput={(e) => setData('password', e.target.value)}
                                                placeholder="Password"
                                                valueState={errors.password ? 'Negative' : 'None'}
                                                valueStateMessage={errors.password ? <div>{errors.password}</div> : undefined}
                                                style={{ width: '100%' }}
                                                icon={
                                                    <Icon
                                                        name={showPassword ? 'hide' : 'show'}
                                                        mode="Interactive"
                                                        showTooltip
                                                        accessibleName={togglePasswordLabel}
                                                        onClick={() => setShowPassword((prev) => !prev)}
                                                    />
                                                }
                                            />
                                            {canResetPassword && (
                                                <div style={{ textAlign: 'right', marginTop: '0.5rem' }}>
                                                    <Ui5Link
                                                        href={route('password.request')}
                                                        tabIndex={5}
                                                        onClick={(e) => {
                                                            e.preventDefault();
                                                            router.visit(route('password.request'));
                                                        }}
                                                    >
                                                        {t('forgotPassword')}
                                                    </Ui5Link>
                                                </div>
                                            )}
                                        </FlexBox>

                                        <CheckBox
                                            id="remember"
                                            name="remember"
                                            tabIndex={3}
                                            text={t('rememberMe')}
                                            checked={data.remember}
                                            onChange={(e) => setData('remember', e.target.checked)}
                                        />

                                        <Button
                                            type="Submit"
                                            design="Emphasized"
                                            tabIndex={4}
                                            disabled={processing}
                                            loading={processing}
                                            loadingDelay={0}
                                            style={{ width: '100%' }}
                                        >
                                            {t('signIn')}
                                        </Button>

                                        <Button
                                            design="Transparent"
                                            tabIndex={5}
                                            style={{ width: '100%' }}
                                            onClick={() => router.visit(route('home'))}
                                        >
                                            {t('backToHome')}
                                        </Button>
                                    </FlexBox>
                                </form>
                            </FlexBox>
                        </div>
                    </FlexBox>
                    <div className={styles.footer}>
                        <Text className={styles.footerText}>© Pumpkin Corporation Company Limited | Bangkok {new Date().getFullYear()}</Text>
                        <Text className={styles.footerText}>{APP_VERSION_TEXT}</Text>
                    </div>
                </div>

                <div className={styles.heroPanel}>
                    <FlexBox
                        direction="Column"
                        alignItems="Center"
                        className={styles.heroContent}
                        style={{ gap: '0.5rem', position: 'relative', textAlign: 'center', padding: '0 3rem', maxWidth: 420 }}
                    >
                        <span className={styles.heroLogo}>
                            <AppLogoIcon style={{ width: 96, height: 96 }} />
                        </span>
                        <Title level="H2" size="H2" wrappingType="Normal">
                            PIM Pumpkin
                        </Title>
                        <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{t('appTagline')}</Text>
                    </FlexBox>
                </div>
            </div>
        </>
    );
}

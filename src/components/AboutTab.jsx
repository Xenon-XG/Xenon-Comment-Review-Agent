import { Card, CardBody, CardHeader, ExternalLink } from '@wordpress/components';
import { useLang } from '../i18n';

const { version } = window.xcraData || {};

export default function AboutTab() {
    const { t } = useLang();

    return (
        <div className="xcra-about-tab">
            {/* License Section */}
            <Card className="xcra-card">
                <CardHeader className="xcra-card-header">
                    <h2 className="xcra-card-title">{t('about.license_title')}</h2>
                </CardHeader>
                <CardBody className="xcra-card-body">
                    <ol className="xcra-about-list">
                        <li>{t('about.license_1')}</li>
                        <li>{t('about.license_2')}</li>
                    </ol>
                </CardBody>
            </Card>

            {/* Usage Notes */}
            <Card className="xcra-card">
                <CardHeader className="xcra-card-header">
                    <h2 className="xcra-card-title">{t('about.usage_title')}</h2>
                </CardHeader>
                <CardBody className="xcra-card-body">
                    <ol className="xcra-about-list">
                        <li>{t('about.usage_1')}</li>
                        <li>{t('about.usage_2')}</li>
                        <li>{t('about.usage_3')}</li>
                        <li>{t('about.usage_4')}</li>
                    </ol>
                </CardBody>
            </Card>

            {/* Plugin Info Table */}
            <Card className="xcra-card">
                <CardHeader className="xcra-card-header">
                    <h2 className="xcra-card-title">{t('about.info_title')}</h2>
                </CardHeader>
                <CardBody className="xcra-card-body">
                    <table className="xcra-about-table">
                        <tbody>
                            <tr>
                                <th>{t('about.info_name')}</th>
                                <td>Xenon Comment Review Agent</td>
                            </tr>
                            <tr>
                                <th>{t('about.info_version')}</th>
                                <td>{version || '1.0.0'}</td>
                            </tr>
                            <tr>
                                <th>{t('about.info_author')}</th>
                                <td>Xenon</td>
                            </tr>
                            <tr>
                                <th>{t('about.info_license')}</th>
                                <td>GPLv2 or later</td>
                            </tr>
                            <tr>
                                <th>{t('about.info_php')}</th>
                                <td>7.4+</td>
                            </tr>
                            <tr>
                                <th>{t('about.info_wp')}</th>
                                <td>6.0+</td>
                            </tr>
                        </tbody>
                    </table>
                </CardBody>
            </Card>

            {/* GitHub Link */}
            <Card className="xcra-card">
                <CardHeader className="xcra-card-header">
                    <h2 className="xcra-card-title">{t('about.links_title')}</h2>
                </CardHeader>
                <CardBody className="xcra-card-body">
                    <div className="xcra-about-links">
                        <ExternalLink href="https://github.com/Xenon-XG/Xenon-Comment-Review-Agent">
                            GitHub — Xenon-XG/Xenon-Comment-Review-Agent
                        </ExternalLink>
                    </div>
                </CardBody>
            </Card>
        </div>
    );
}

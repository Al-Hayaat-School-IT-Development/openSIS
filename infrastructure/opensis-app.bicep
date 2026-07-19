// Al-Hayaat — openSIS Classic Container App
// Resource Group: rg-alhayaat-e-sign-prod (shared container platform)
//
// Runs the openSIS image built from this repo's Dockerfile (az acr build)
// against the MySQL Flexible Server al-hayaat-prod-mysql (infra RG).
// Data.php is regenerated from OPENSIS_DB_* env vars at boot (entrypoint).
//
// Deploy:
//   az deployment group create \
//     --resource-group rg-alhayaat-e-sign-prod \
//     --template-file infrastructure/opensis-app.bicep \
//     --parameters environment=prod identityResourceId=<shared identity id>

@description('Environment name (dev, staging, prod)')
param environment string = 'prod'

@description('Location for all resources')
param location string = resourceGroup().location

@description('Public hostname openSIS is served on')
param opensisHost string = 'sis.alhayaat.ca'

@description('openSIS image tag in ACR')
param imageTag string = '9.3.1'

@description('Resource ID of the shared user-assigned managed identity (al-hayaat-prod-identity)')
param identityResourceId string

@description('Key Vault name holding the MySQL password secret')
param keyVaultName string = 'al-hayaat-prod-kv'

@description('MySQL server FQDN')
param mysqlHost string = 'al-hayaat-prod-mysql.mysql.database.azure.com'

@description('MySQL admin user')
param mysqlUser string = 'opensisadmin'

@description('openSIS database name')
param mysqlDatabase string = 'opensis'

@description('Resource ID of the managed certificate for opensisHost. Empty on first deploy (bind with `az containerapp hostname bind`, then pass the cert ID so redeploys keep the binding).')
param managedCertificateId string = ''

var tags = {
  project: 'al-hayaat-school'
  environment: environment
  stack: 'opensis-app'
}

resource containerAppsEnv 'Microsoft.App/managedEnvironments@2024-03-01' existing = {
  name: 'alhayaat-apps-env-${environment}'
}

resource acr 'Microsoft.ContainerRegistry/registries@2023-11-01-preview' existing = {
  name: 'alhayaatacr${environment}'
}

var kvSecretUriBase = 'https://${keyVaultName}${az.environment().suffixes.keyvaultDns}/secrets'

resource opensis 'Microsoft.App/containerApps@2024-03-01' = {
  name: 'opensis-${environment}'
  location: location
  tags: tags
  identity: {
    type: 'UserAssigned'
    userAssignedIdentities: {
      '${identityResourceId}': {}
    }
  }
  properties: {
    managedEnvironmentId: containerAppsEnv.id
    configuration: {
      ingress: {
        external: true
        targetPort: 80
        transport: 'http'
        allowInsecure: false
        customDomains: empty(managedCertificateId)
          ? null
          : [
              {
                name: opensisHost
                bindingType: 'SniEnabled'
                certificateId: managedCertificateId
              }
            ]
      }
      registries: [
        {
          server: acr.properties.loginServer
          identity: identityResourceId
        }
      ]
      secrets: [
        {
          name: 'mysql-password'
          keyVaultUrl: '${kvSecretUriBase}/OPENSIS-MYSQL-ADMIN-PASSWORD'
          identity: identityResourceId
        }
      ]
    }
    template: {
      containers: [
        {
          name: 'opensis'
          image: '${acr.properties.loginServer}/opensis:${imageTag}'
          resources: {
            cpu: json('0.5')
            memory: '1Gi'
          }
          env: [
            { name: 'OPENSIS_DB_HOST', value: mysqlHost }
            { name: 'OPENSIS_DB_USER', value: mysqlUser }
            { name: 'OPENSIS_DB_PASSWORD', secretRef: 'mysql-password' }
            { name: 'OPENSIS_DB_NAME', value: mysqlDatabase }
            { name: 'OPENSIS_DB_PORT', value: '3306' }
          ]
          probes: [
            {
              // TCP for consistency with docuseal-prod: ACA HTTP probes have
              // been observed speaking TLS to plain-HTTP backends.
              type: 'Startup'
              tcpSocket: { port: 80 }
              initialDelaySeconds: 10
              periodSeconds: 10
              failureThreshold: 12
            }
          ]
        }
      ]
      scale: {
        minReplicas: 1
        maxReplicas: 1
      }
    }
  }
}

output fqdn string = opensis.properties.configuration.ingress.fqdn
output appName string = opensis.name

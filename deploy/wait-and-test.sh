#!/bin/bash
# Verificacion final completa
sleep 240
echo "########## 1. INTEGRACION ADMIN ##########"
bash /home/deploy/admin-integration-test.sh
echo ""
echo "########## 2. FLUJO KYC COMPLETO ##########"
bash /home/deploy/kyc-integration-test.sh
echo ""
echo "########## 3. TEST DE HUMO DE LA API ##########"
bash /home/deploy/api-smoke-test.sh

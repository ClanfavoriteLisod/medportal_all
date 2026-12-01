<?php

namespace backend\models\search;

use common\models\AuditLog;
use yii\data\ActiveDataProvider;

class AuditLogSearch extends AuditLog
{
    public $username;

    public function rules()
    {
        return [
            [['entity', 'action'], 'safe'],
            [['user_id'], 'integer'],
            [['username'], 'safe'],
        ];
    }

    public function search(array $params): ActiveDataProvider
    {
        $query = AuditLog::find()->with('user')->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC]);

        $dataProvider = new ActiveDataProvider([
            'query' => $query,
            'pagination' => ['pageSize' => 50],
            'sort' => false,
        ]);

        $this->load($params);

        if (!$this->validate()) {
            return $dataProvider;
        }

        $query->andFilterWhere(['entity' => $this->entity, 'action' => $this->action]);

        if ($this->username !== null && $this->username !== '') {
            $query->joinWith(['user u'])->andWhere(['like', 'u.username', $this->username]);
        }

        return $dataProvider;
    }
}
